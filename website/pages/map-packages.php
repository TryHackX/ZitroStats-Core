<?php
declare(strict_types=1);

function rotation_size(int $bytes): string
{
    return $bytes<1048576 ? number_format($bytes/1024,1).' KiB' : number_format($bytes/1048576,1).' MiB';
}

function rotation_wants_json(): bool
{
    return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
}

function rotation_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo json_encode($payload, JSON_THROW_ON_ERROR);
}

function rotation_challenge(int $sid): array
{
    $nonce = local_challenge('upload:'.$sid);
    return ['nonce'=>$nonce, 'image'=>url(['s'=>$sid,'p'=>'api','f'=>'reportimg','nonce'=>$nonce])];
}

// $dir and $sid: the server that takes the package (the lead of shared map files, map_files_upload_targets);
// $challenge: the server the page's image code was made for. The errors and the receipt go back to the page it was
// sent from (the scope of the request: one server, several or all).
function rotation_submit_package(string $dir, int $sid, ?int $challenge = null): void
{
    // the form also sits on the page of the map archive: its errors and the receipt come back to the page it was sent from
    $back = ($_POST['back'] ?? '') === 'allmaps' && !all_servers_view() && allmaps_visible(server_id()) ? 'allmaps' : 'maplist';
    $target = ['s'=>server_scope_param(), 'p'=>$back];
    $policy = rotation_policy($sid);
    try {
        if (!$_POST && !$_FILES && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            rotation_input_error(rot_label('The server could not receive this ZIP. Check the file size.','Serwer nie odebrał paczki ZIP. Sprawdź rozmiar pliku.'));
        }
        $id = rotation_upload($dir, $sid, $policy, $challenge);
        // the package goes on the signed-in member's page (lib/uploads.php)
        uploads_record($sid, $id);
    } catch (DomainException $e) {
        if (rotation_wants_json()) {
            $payload = ['error'=>$e->getMessage()];
            if (csrf_ok() && rotation_can_upload($policy) && !captcha_for('upload') && function_exists('imagepng')) {
                $payload['challenge'] = rotation_challenge($challenge ?? $sid);
            }
            rotation_json($payload, 422);
        } else {
            flash('bad', $e->getMessage());
            redirect(url($target + ['upload'=>1]).'#map-upload');
        }
        return;
    }

    // A receipt belongs to the submitting browser and the chosen game server.
    // The moderation queue and archive names are never exposed through this endpoint.
    session_need();
    $receipts = array_filter($_SESSION['map_receipts'] ?? [], static fn($r) => $r['until'] >= time());
    $receipts[$id] = ['server'=>$sid, 'until'=>time()+86400];
    $_SESSION['map_receipts'] = array_slice($receipts, -32, null, true);
    $destination = url($target + ['receipt'=>$id]).'#package-receipt';
    if (rotation_wants_json()) rotation_json(['location'=>$destination], 202);
    else redirect($destination);
}

function rotation_owns_receipt(int $sid, string $id): bool
{
    if (!preg_match('/^[a-f0-9]{32}$/D', $id)) return false;
    $entry = $_SESSION['map_receipts'][$id] ?? null;
    return $entry && $entry['server'] === $sid && $entry['until'] >= time();
}

// the note of the admin's pages of a shared server that is not the lead (Map rotation -> Upload policy, Map
// submissions): its packages go to the lead, under the lead's upload policy; $tab and $anchor: the lead's page linked
// The right a moderator needs for a decision about a package (lib/rights.php)
const PACKAGE_RIGHTS = ['approve'=>'mod_packs_yes', 'reject'=>'mod_packs_no', 'deduplicate'=>'mod_packs_off', 'shelve'=>'mod_packs_off', 'unshelve'=>'mod_packs_off', 'uninstall'=>'mod_packs_del'];

// The page of the packages of $sid: in the panel for an admin, in the moderation for a moderator
function packages_page(int $sid): array
{
    return is_admin() ? ['p'=>'admin','a'=>'submissions','s'=>$sid] : ['p'=>'moderate','t'=>'packages','s'=>$sid];
}

// What a moderator did with a package, in the log of the moderation (an admin's decisions are in the history of the rotation)
function package_mod_log(int $sid, string $dir, string $action, string $ref, string $map = ''): void
{
    $maps = $map !== '' ? [$map] : array_column((array)(read_json_file($dir.'/reviews/'.$ref.'.json', [], 32)['maps'] ?? []), 'name');
    community_log(community_actor(), 'pack_'.$action, null, $sid, 'package', substr($ref, 0, 8), implode(', ', $maps));
}

function rotation_lead_note(int $sid, string $tab, string $anchor = ''): string
{
    $lead = map_files_upload_target($sid);
    if ($lead === $sid) return '';
    $name = (string) (registered_servers()[$lead]['name'] ?? '#'.$lead);
    return '<p class="note info rotation-lead-note">'.site_icon('link').' '.h(t($tab === 'submissions' ? 'up_lead_queue' : 'up_lead_policy', $name))
        .' <a href="'.h(url($tab === 'submissions' ? packages_page($lead) : ['p'=>'admin','a'=>$tab,'s'=>$lead]).$anchor).'">'.h(t('up_lead_open', $name)).'</a></p>';
}

// the server that holds the package of a receipt of this browser, when the servers $sids of the page send their
// packages there (map_files_upload_targets); null: none of them
function rotation_receipt_server(array $sids, string $id): ?int
{
    foreach (array_keys(map_files_upload_targets($sids)) as $to) {
        if (rotation_owns_receipt((int) $to, $id)) return (int) $to;
    }
    return null;
}

function rotation_status_label(string $status): string
{
    return match ($status) {
        'waiting'=>rot_label('Waiting for validation','Oczekuje na walidację'),
        'pending'=>rot_label('Awaiting review','Do decyzji'),
        'approved'=>rot_label('Installed','Zainstalowano'),
        'rejected'=>rot_label('Rejected','Odrzucono'),
        'duplicate'=>rot_label('Duplicate package','Duplikat paczki'),
        'duplicate_removed'=>rot_label('Duplicate removed','Usunięto duplikat'),
        'removed'=>rot_label('Removed from the server','Usunięto z serwera'),
        'invalid'=>rot_label('Validation failed','Błąd walidacji'),
        'failed'=>rot_label('Inspection interrupted','Przerwano weryfikację'),
        default=>rot_label('Unknown status','Nieznany status'),
    };
}

function rotation_issue_label(string $reason): string
{
    return match ($reason) {
        'installed'=>rot_label('The server already has these maps and assets.','Te mapy i zasoby są już zainstalowane na serwerze.'),
        'pending'=>rot_label('The same package was sent earlier, and an admin decides about that one.','Taka sama paczka została wysłana wcześniej i to o niej decyduje administrator.'),
        'missing'=>rot_label('The package is missing files required by a map.','W paczce brakuje plików wymaganych przez mapę.'),
        'conflict'=>rot_label('Some files conflict with installed assets.','Część plików koliduje z zainstalowanymi zasobami.'),
        'export_warning'=>rot_label('The downloaded ZIP lists missing assets. Add those files, remove missing-assets.txt and submit it again.','Pobrany ZIP zawiera listę brakujących zasobów. Dołącz wymienione pliki, usuń missing-assets.txt i prześlij paczkę ponownie.'),
        default=>rot_label('Check the ZIP structure, map files and referenced assets.','Sprawdź strukturę ZIP, pliki map i wymagane zasoby.'),
    };
}

function rotation_receipt_status(string $dir, string $id): array
{
    $path = $dir.'/reviews/'.$id.'.json';
    $data = @file_get_contents($path);
    $record = $data === false ? [] : json_decode($data, true, 32, JSON_THROW_ON_ERROR);
    $status = $record['status'] ?? 'waiting';
    if (!$record && is_file($dir.'/jobs/'.$id.'.json')) {
        $job = json_decode(file_get_contents($dir.'/jobs/'.$id.'.json'), true, 8);
        if (($job['status'] ?? '') === 'error') $status = 'failed';
        elseif (($job['outcome'] ?? '') === 'duplicate_removed') $status = 'duplicate_removed';
        // a package the check refused, removed from the list later (tools/map_rotation.py expire_reviews)
        elseif (($job['outcome'] ?? '') === 'invalid_removed') $status = 'invalid';
    }
    $message = match ($status) {
        'waiting'=>rot_label('The game host will check the maps, assets and installed versions.','Serwer gry sprawdzi mapy, pliki zasobów i zainstalowane wersje.'),
        'pending'=>empty($record['blocked_reason'])
            ? rot_label('The package passed validation and is waiting for a moderator.','Paczka przeszła walidację i czeka na decyzję moderatora.')
            : rotation_issue_label($record['blocked_reason']),
        'approved'=>rot_label('A moderator approved the installation.','Moderator zatwierdził instalację.'),
        'rejected'=>rot_label('A moderator declined this submission.','Moderator odrzucił zgłoszenie.'),
        'removed'=>rot_label('An admin removed these maps from the server.','Administrator usunął te mapy z serwera.'),
        'duplicate_removed'=>rot_label('This repeated submission was removed.','Powtórzone zgłoszenie usunięto.'),
        'failed'=>rot_label('The host could not inspect the submission. Give its number to a moderator.','Serwer nie ukończył weryfikacji. Przekaż numer zgłoszenia moderatorowi.'),
        // the sender reads the reason of the check too (with the file it comes from)
        default=>trim(rotation_issue_label($record['reason'] ?? '').(($record['reason'] ?? '') === 'invalid' && is_string($record['error'] ?? null)
            ? ' '.map_check_error_text($record['error']) : '')),
    };
    return ['status'=>$status, 'label'=>rotation_status_label($status), 'message'=>$message];
}

function rotation_receipt_card(string $dir, int $sid, string $id): void
{
    $receipt = rotation_receipt_status($dir, $id);
    $href = url(['s'=>$sid, 'p'=>'maplist', 'receipt'=>$id]);
    echo '<section id="package-receipt" class="card package-receipt" data-receipt="'.h($href).'" data-state="'.h($receipt['status']).'">'
        .'<div aria-live="polite"><h2>'.site_icon('upload').' <span data-label>'.h($receipt['label']).'</span></h2>'
        .'<p data-message>'.h($receipt['message']).'</p></div>'
        .'<small class="dim">'.h(rot_label('Submission','Zgłoszenie')).' #'.h(substr($id,0,8)).'</small>'
        .' <a class="small" href="'.h($href).'#package-receipt">'.h(rot_label('Check status','Sprawdź status')).'</a></section>';
}

function rotation_upload_byte_limit(array $policy): int
{
    $limit = (int)$policy['size'] * 1048576;
    foreach (['upload_max_filesize','post_max_size'] as $setting) {
        $quantity = trim((string)ini_get($setting));
        if (preg_match('/^(\d+)\s*([KMG]?)$/iD', $quantity, $match)) {
            $factor = [''=>1, 'K'=>1024, 'M'=>1048576, 'G'=>1073741824][strtoupper($match[2])];
            $bytes = (float)$match[1] * $factor;
            if ($bytes > 0 && $bytes < $limit) $limit = (int)$bytes;
        }
    }
    return $limit;
}

// The targets of the packages of the servers $sids (map_files_upload_targets) whose upload policy lets this visitor send.
// The image code of the form is made for the first of them, and page_maplist checks it against the first of them.
function rotation_upload_targets(array $sids): array
{
    return array_filter(map_files_upload_targets($sids), static fn(int $to): bool => rotation_can_upload(rotation_policy($to)), ARRAY_FILTER_USE_KEY);
}

// The form "Submit a map package" of the pages of the servers $sids (one server, several or all of them): the lead of
// shared map files takes the packages of the page of any shared server too. Several targets (rotation_upload_targets): a
// select names them (the shared servers as one, by all their names). It posts to the page's own address (its scope of
// servers).
function rotation_upload_form(array $sids, string $page = 'maplist'): void
{
    $targets = rotation_upload_targets($sids);
    if (!$targets) {
        // nobody may send here, or only a visitor who signs in
        $signIn = player_rating_identity() === null && !is_admin()
            && array_filter(array_keys(map_files_upload_targets($sids)), static fn(int $to): bool => in_array(rotation_policy($to)['group'], ['members', 'all'], true));
        if ($signIn) echo '<p class="package-signin">'.site_icon('upload').'<a href="'.h(player_signin_url()).'">'.h(t('up_signin')).'</a></p>';
        return;
    }
    $provider = captcha_for('upload');
    if (!$provider && !function_exists('imagepng')) return;
    $first = (int) array_key_first($targets);
    // every target has its own limit: assets/map-packages.js checks the file and words the field by the chosen one
    $limits = $size = $limit = [];
    foreach (array_keys($targets) as $to) {
        $bytes = $limits[$to] = rotation_upload_byte_limit(rotation_policy((int) $to));
        $size[$to] = $bytes % 1048576 === 0 ? ($bytes / 1048576).' MiB' : rotation_size($bytes);
        $limit[$to] = rot_label('One ZIP up to','Jedno archiwum ZIP do').' '.$size[$to];
    }
    $alike = count(array_unique($limits)) === 1;
    $own = static fn(int $to): string => ' data-max="'.$limits[$to].'" data-limit="'.h($limit[$to]).'"';
    $prompt = rot_label('Drop a ZIP here or choose a file','Upuść ZIP tutaj lub wybierz plik');
    $servers = registered_servers();
    $shared = map_files_shared();
    $label = static function (int $to) use ($servers, $shared): string {
        $ids = count($shared) > 1 && $shared[0] === $to ? $shared : [$to];
        return implode(' + ', array_map(static fn(int $id): string => (string) ($servers[$id]['name'] ?? '#'.$id), $ids));
    };
    $where = '';
    if (count($targets) > 1) {
        $where = '<label class="package-target">'.h(t('up_to_label')).'<select name="to" required>';
        foreach (array_keys($targets) as $to) {
            $where .= '<option value="'.(int) $to.'"'.$own((int) $to).'>'.h($label((int) $to).($alike ? '' : ' · '.$size[$to])).'</option>';
        }
        $where .= '</select></label>';
    } else {
        $where = '<input type="hidden" name="to" value="'.$first.'"'.$own($first).'>';
    }
    // the page of a shared server, or a view with one: where the package goes and that the others get its maps too
    $note = '';
    foreach (array_keys($targets) as $to) {
        if (map_files_members((int) $to)) {
            $note .= '<p class="package-help package-shared">'.site_icon('link').' '.h(t('up_shared_note', $label((int) $to), (string) ($servers[$to]['name'] ?? '#'.$to))).'</p>';
        }
    }
    echo '<details id="map-upload" class="card package-upload"'.(get_int('upload')===1?' open':'').'><summary>'
        .site_icon('upload').'<strong>'.h(rot_label('Submit a map package','Wyślij paczkę map')).'</strong><span>ZIP'.($alike ? ' · '.h($size[$first]) : '').'</span></summary>'
        .'<form class="package-form" method="post" action="'.h(url(['p'=>'maplist'])).'" enctype="multipart/form-data"'
        .' data-provider="'.h($provider['provider'] ?? '').'">'.csrf_field()
        .($page === 'allmaps' ? '<input type="hidden" name="back" value="allmaps">' : '').$where.$note
        .'<div class="package-file"><label class="package-drop">'.site_icon('upload')
        .'<strong data-file-name>'.h($prompt).'</strong><span data-file-size>'.h($limit[$first]).'</span>'
        .'<input type="file" name="package" accept=".zip,application/zip" required aria-label="'.h($prompt).'"></label>'
        .'<p class="package-help">'.h(rot_label('Include maps in','Umieść mapy w')).' <code>maps/*.pms</code>'
        .h(rot_label(' and their assets in ',' oraz używane przez nie zasoby w ')).'<code>scenery-gfx/</code>, <code>textures/</code>, <code>textures/edges/</code>.'
        .' '.h(sprintf(rot_label('One ZIP holds up to %d maps and %d files: split a larger pack.','W jednym ZIP-ie zmieści się do %d map i %d plików: większą paczkę trzeba podzielić.'),
            PACKAGE_MAPS_MAX, PACKAGE_FILES_MAX))
        // what the game host accepts besides (tools/map_assets.py package_path)
        .' '.h(rot_label('A pack of Map Packer goes as it is: folders in any letter case or inside a folder of the pack are fine, and other files (README, lists) are left out.',
            'Paczka z Map Packera przejdzie bez zmian: foldery mogą mieć dowolną wielkość liter albo leżeć w folderze paczki, a inne pliki (README, listy) zostaną pominięte.')).'</p></div>'
        .'<div class="package-verification">';
    if ($provider) {
        echo captcha_widget('upload',true).'<noscript>'.h(rot_label('Enable JavaScript to complete the verification.','Włącz JavaScript, aby ukończyć weryfikację.')).'</noscript>';
    } else {
        $challenge = rotation_challenge($first);
        echo '<label class="package-code">'.h(t('report_code')).'<span><img width="166" height="48" alt="'.h(t('report_code')).'" src="'.h($challenge['image']).'">'
            .'<input type="text" name="code" minlength="6" maxlength="6" size="7" autocomplete="off" autocapitalize="characters" spellcheck="false" required></span></label>'
            .'<input type="hidden" name="nonce" value="'.h($challenge['nonce']).'">';
    }
    echo '<button type="submit" class="primary">'.site_icon('upload').h(rot_label('Submit for review','Wyślij do sprawdzenia')).'</button></div>'
        .'<div class="package-feedback" hidden><progress max="100" aria-label="'.h(rot_label('Upload progress','Postęp wysyłania')).'"></progress>'
        .'<span role="status" aria-live="polite"></span></div></form></details>';
}

// A submitted package for the moderator (a decision for each map). $others: the other servers of the
// site with a rotation, where the chosen maps can be installed too (without their rotation).
// $sender: who sent it signed in (uploads_senders()), $time: when its review last changed; $away: it was taken off
// the list, $leaving: the game host is removing it now
function rotation_review_card(array $review, string $fields, array $registered, array $others = [], ?array $sender = null, int $time = 0, bool $away = false, bool $leaving = false): void
{
    $maps = (array)$review['maps'];
    $status = (string)$review['status'];
    $duplicate = rotation_duplicate($review) !== '';
    if ($duplicate) $status='duplicate';
    $tone = match ($status) { 'approved'=>'ok', 'invalid','rejected'=>'bad', 'pending'=>'info', 'removed'=>'', default=>'warn' };
    // a package is named by its maps (a package the check refused by the maps it found), and its number tells
    // packages of the same maps apart (every package is kept under its own number, whatever the name of its ZIP)
    $names = $maps ? array_values(array_filter(array_column($maps, 'name'), 'is_string'))
        : array_values(array_filter((array)($review['found'] ?? []), 'is_string'));
    $number = '#'.substr($review['id'], 0, 8);
    $title = $names[0] ?? $number;
    if (count($names)>1) $title .= ' +'.(count($names)-1);
    $zipSize = isset($review['zip_bytes']) ? '<small class="dim">'.h(rotation_size($review['zip_bytes'])).'</small>' : '';
    // a package a moderator approved on another server of the site
    $origin = registered_servers()[(int)($review['origin'] ?? 0)]['name'] ?? '';
    if ($origin !== '') $zipSize .= '<small class="dim">'.h(sprintf(rot_label('from %s','z serwera %s'), $origin)).'</small>';
    // the maps it holds, who sent it and when (a guest's or an older package has no sender)
    $meta = ($names ? '<small class="dim package-number">'.h($number).'</small>' : '')
        .'<small class="dim">'.h(count_label(count($names), 'map', 'maps', 'mapa', 'mapy', 'map')).'</small>';
    if ($sender !== null) {
        $who = $sender['link'] !== '' ? '<a href="'.h($sender['link']).'">'.h($sender['name']).'</a>' : h($sender['name']);
        $meta .= '<small class="dim">'.sprintf(h(rot_label('sent by %s','nadawca: %s')), $who).'</small>';
        $time = $sender['created'];
    }
    if ($time > 0) $meta .= '<small class="dim">'.h(date('Y-m-d H:i', $time)).'</small>';
    $zipSize = '<span class="package-meta">'.$meta.$zipSize.'</span>';
    echo '<details class="package-review"><summary><strong>'.h($title).'</strong>'.$zipSize.'<span class="badge '.($leaving ? 'info' : $tone).'">'
        .h($leaving ? rot_label('Being removed','Trwa usuwanie') : rotation_status_label($status)).'</span></summary>'
        .'<div class="package-review-body">';
    $blocked = $review['blocked_reason'] ?? '';
    // a worker before 7.4.0 told the problems of the whole package, not of each map
    $perMap = $maps && array_key_exists('files', $maps[0]);
    if (!$perMap) {
        if (!$blocked && !empty($review['conflicts'])) $blocked = 'conflict';
        foreach ($maps as $map) if (!$blocked && !empty($map['missing'])) $blocked = 'missing';
    }
    if ($blocked || in_array($status, ['invalid','duplicate'], true)) {
        echo '<p class="note warn">'.h(rotation_issue_label($blocked ?: ($review['reason'] ?? ''))).'</p>';
        // the reason in the page's language, with the file it comes from. A reason the line above words
        // already (a conflict, missing files of an older worker's review) is not said again in English
        $worded = in_array($blocked ?: ($review['reason'] ?? ''), ['conflict','missing','installed','pending'], true);
        if (!$duplicate && !$worded && !empty($review['error'])) echo '<p class="small dim package-error">'.h(map_check_error_text((string)$review['error'])).'</p>';
    }
    $installing = !empty($review['installing']);
    // a moderator sees the choices and the buttons the admins let the moderators use
    $accepts = mod_may('mod_packs_yes');
    $swaps = mod_may('mod_packs_swap');
    $deciding = $status==='pending' && !$blocked && $accepts;
    // each map of an accepted package can go by itself, while it has several
    $single = $leaving || count(rotation_package_installed($review)) < 2 ? [] : rotation_package_installed($review);
    $form = 'package-'.$review['id'];
    $decided = (array)($review['decisions'] ?? []);
    $updates = false;
    $missingAny = false;
    foreach ($maps as $i=>$map) {
        // a map with missing files can go in without them after a look (confirm_missing under the maps,
        // tools/map_rotation.py); a conflicting file still keeps a map out
        $conflict = !empty($map['conflicts']);
        $missing = !$conflict && !empty($map['missing']);
        $locked = !$swaps && !empty($map['update']);
        $problem = $conflict || $locked || !empty($map['missing']);
        $missingAny = $missingAny || $missing;
        $updates = $updates || (!$conflict && !$locked && !empty($map['update']));
        // only a map that cannot go in is dimmed (one with missing files can, after a look)
        echo '<div class="package-map'.($conflict ? ' has-problem' : ($missing ? ' has-missing' : '')).'">';
        if (!empty($map['thumb'])) {
            $thumb = '<img class="thumb" loading="lazy" decoding="async" width="104" height="78" alt="" src="'
                .h(url(['p'=>'maplist','s'=>server_id(),'image'=>$map['thumb']])).'">';
            echo ($decided[$map['name']] ?? '') === 'removed' ? '<span>'.$thumb.'</span>' : map_preview_link($map['name'],server_id(),$thumb,$review['id']);
        }
        $profile = $registered[mb_strtolower($map['name'])] ?? null;
        $caption = $profile !== null ? map_link($profile) : h($map['name']);
        $metrics = [
            // a package the worker could not read has no figures of its maps
            rot_label('Dimensions','Wymiary')=>isset($map['width'], $map['height']) ? (int)$map['width'].' × '.(int)$map['height'] : '–',
            rot_label('Polygons','Polygony')=>isset($map['polygons']) ? (int)$map['polygons'] : '–',
            rot_label('Assets','Zasoby')=>count((array)($map['assets'] ?? [])),
        ];
        if (isset($map['scenery'])) {
            $metrics[rot_label('Sceneries','Scenerie')] = ((int)$map['scenery']-count((array)($map['scenery_removed'] ?? []))).' / '.(int)$map['scenery'];
        }
        echo '<div class="package-map-info"><strong>'.$caption.'</strong>'
            .(empty($map['update']) || ($decided[$map['name']] ?? '') === 'skip' ? '' : ($status==='pending'
                ? ' <span class="badge warn">'.h(rot_label('Replaces the installed map','Zastąpi zainstalowaną mapę')).'</span>'
                : ($status==='approved' ? ' <span class="badge">'.h(rot_label('Replaced an earlier version','Zastąpiła wcześniejszą wersję')).'</span>' : '')))
            .($decided ? ' '.rotation_decision_badge((string)($decided[$map['name']] ?? 'skip')) : '')
            .'<dl class="package-metrics">';
        foreach ($metrics as $label=>$value) echo '<div><dt>'.h($label).'</dt><dd>'.h((string)$value).'</dd></div>';
        echo '</dl>';
        $removed = (array)($map['scenery_removed'] ?? []);
        if ($removed) {
            echo '<p class="package-clean" title="'.h(implode(', ', array_slice($removed, 0, 60))).'">'.site_icon('clean')
                .h(sprintf(rot_label('Installed without %d unused scenery entries (%s smaller)','Instalacja bez %d nieużywanych wpisów scenerii (mniejsza o %s)'),
                    count($removed), rotation_size(55*count($removed)))).'</p>';
        }
        // bytes after the waypoints, which the game never reads, are cut at installation (tools/map_assets.py)
        $trailer = (int)($map['trailer'] ?? 0);
        if ($trailer > 0) {
            echo '<p class="package-clean">'.site_icon('clean').h(sprintf(rot_label('Installed without %s of extra data at the end of the file, which the game does not read',
                'Instalacja bez %s zbędnych danych na końcu pliku, których gra nie czyta'), $trailer < 1024 ? $trailer.' B' : rotation_size($trailer))).'</p>';
        }
        if ($locked && $deciding) echo '<p class="package-missing-note">'.site_icon('private').h(rot_label('This map would replace the installed one: only an admin may accept it.','Ta mapa zastąpiłaby już zainstalowaną: może ją przyjąć tylko admin.')).'</p>';
        if ($missing && $deciding) {
            echo '<p class="package-missing-note">'.site_icon('flag').h(rot_label('Files are missing (listed below). You can install the map without them: choose it and confirm under the maps. The preview shows the default texture of the game in place of a missing one.',
                'Brakuje plików (lista niżej). Możesz zainstalować mapę bez nich: wybierz ją i potwierdź pod mapami. Podgląd pokazuje w miejscu brakującej tekstury domyślną teksturę gry.')).'</p>';
        }
        echo '</div>';
        if ($deciding) {
            // the map's choice belongs to the decision form below (form=); a map with missing files starts as left out
            echo '<fieldset class="package-choice"><legend class="sr-only">'.h(sprintf(rot_label('Decision: %s','Decyzja: %s'), $map['name'])).'</legend>';
            foreach (['rotation'=>rot_label('Rotation','Do maplisty'), 'files'=>rot_label('Files only','Tylko pliki'), 'skip'=>rot_label('Reject','Odrzuć')] as $value=>$label) {
                $off = ($conflict || $locked) && $value!=='skip';
                $on = $problem ? $value==='skip' : $value==='rotation';
                echo '<label><input type="radio" form="'.h($form).'" name="map['.$i.']" value="'.$value.'"'.($on ? ' checked' : '').($off ? ' disabled' : '')
                    .($missing && $value!=='skip' ? ' data-missing' : '').(!empty($map['update']) && $value!=='skip' ? ' data-update' : '').'>'
                    .'<span>'.h($label).'</span></label>';
            }
            echo '</fieldset>';
        } elseif (in_array($map['name'], $single, true)) {
            echo rotation_uninstall_form($review, $fields, (string)$map['name']);
        }
        echo '</div>';
        if (!empty($map['missing'])) rotation_review_paths(sprintf(rot_label('Missing assets of %s','Brakujące zasoby: %s'), $map['name']), $map['missing']);
        if (!empty($map['conflicts'])) rotation_review_paths(sprintf(rot_label('Conflicting files of %s','Konflikty plików: %s'), $map['name']), $map['conflicts']);
    }
    if (!$perMap && !empty($review['conflicts'])) rotation_review_paths(rot_label('Conflicting files','Konflikty plików'), $review['conflicts']);
    if (!empty($review['unused'])) rotation_review_paths(rot_label('Files no map uses (left out)','Pliki nieużywane przez mapy (pominięte)'), $review['unused']);
    // files that are no map and no game image (the lists and README of Map Packer) are left out
    if (!empty($review['skipped'])) {
        $skipped = array_values(array_filter((array)$review['skipped'], 'is_string'));
        $more = max(0, (int)($review['skipped_total'] ?? 0) - count($skipped));
        rotation_review_paths(rot_label('Other files of the ZIP (left out)','Inne pliki ZIP-a (pominięte)'), $more ? array_merge($skipped, ['… +'.$more]) : $skipped);
    }
    if (!empty($review['updates']) && $status==='pending') rotation_review_paths(rot_label('Maps to replace','Mapy do zastąpienia'), $review['updates'], true);
    // of a package rejected after its installation had stopped halfway
    if (!empty($review['left'])) rotation_review_paths(rot_label('Files that stayed on the server','Pliki, które zostały na serwerze'), (array)$review['left'], true);
    if (!empty($review['files'])) rotation_review_manifest($review);
    if (($duplicate || $status==='invalid') && !$installing && mod_may('mod_packs_off')) {
        // a package the check refused goes from the list the same way
        echo '<form method="post" class="package-decision">'.$fields.'<input type="hidden" name="ref" value="'.h($review['id']).'">'
            .'<div><button class="ghost" name="action" value="deduplicate">'.site_icon('delete')
            .h($duplicate ? rot_label('Remove duplicate','Usuń duplikat') : rot_label('Remove from the list','Usuń z listy')).'</button>'
            .' <small class="dim">'.h($duplicate ? rot_label('A repeated package leaves the list by itself after a week.','Powtórzona paczka sama zniknie z listy po tygodniu.')
                : rot_label('A refused package leaves the list by itself after a week.','Odrzucona paczka sama zniknie z listy po tygodniu.')).'</small>'
            .'</div></form>';
    } elseif ($status==='pending' && !$accepts && !mod_may('mod_packs_no')) {
        echo '<p class="note info">'.site_icon('review').' '.h(rot_label('You can look through the package; an admin decides about it.','Możesz obejrzeć paczkę; decyduje o niej admin.')).'</p>';
    } elseif ($status==='pending') {
        echo '<form method="post" class="package-decision" id="'.h($form).'">'.$fields.'<input type="hidden" name="ref" value="'.h($review['id']).'">';
        if ($deciding) {
            // both are required only while a map they are about is chosen (assets/panel.js; the approval checks them too)
            $mates = map_files_members(server_id());
            if ($updates) echo '<label><input type="checkbox" name="confirm_updates" data-confirms="data-update"> '.h($mates && !$installing
                ? rot_label('Replace the listed maps, also on the chosen servers with shared map files, and keep a backup of their original PMS files','Zastąp wymienione mapy, także na wybranych serwerach ze wspólnymi plikami map, i zachowaj kopie oryginalnych plików PMS')
                : rot_label('Replace the listed maps and keep a backup of their original PMS files','Zastąp wymienione mapy i zachowaj kopie oryginalnych plików PMS')).'</label>';
            if ($missingAny) echo '<label><input type="checkbox" name="confirm_missing" data-confirms="data-missing"> '.h(rot_label('Install the chosen maps without their missing files','Zainstaluj wybrane mapy bez brakujących plików')).'</label>';
            if ($others && !$installing) {
                echo '<fieldset class="package-servers"><legend>'.h(rot_label('Also install the chosen maps on (without their rotation)','Zainstaluj wybrane mapy także na serwerach (bez maplisty)')).'</legend>';
                // the lead of shared map files ticks the other shared servers: their workers link the installed files to
                // the lead's (tools/map_share.py twin_temp), so every shared server has the maps
                foreach ($others as $id=>$name) {
                    $mate = in_array((int)$id, $mates, true);
                    echo '<label><input type="checkbox" name="servers[]" value="'.(int)$id.'"'.($mate ? ' checked' : '').'> '.h($name)
                        .($mate ? ' <span class="dim small">('.h(t('up_shared_mate')).')</span>' : '').'</label>';
                }
                if (array_intersect($mates, array_map('intval', array_keys($others)))) echo '<small class="dim">'.h(t('up_shared_tick')).'</small>';
                echo '</fieldset>';
            }
        }
        echo '<div>';
        if ($deciding) echo '<button class="primary" name="action" value="approve">'.site_icon('check')
            .h($installing ? rot_label('Resume installation','Wznów instalację') : rot_label('Approve the choices','Zatwierdź wybór')).'</button>';
        if (mod_may('mod_packs_no')) echo '<button name="action" value="reject" formnovalidate>'.site_icon('reject').h(rot_label('Reject package','Odrzuć paczkę')).'</button>'
            .($installing ? ' <small class="dim">'.h(rot_label('The installation stopped halfway. After a rejection the files already copied stay on the server.',
                'Instalacja przerwała się w połowie. Po odrzuceniu pliki, które zdążyły się skopiować, zostaną na serwerze.')).'</small>' : '');
        echo '</div></form>';
    } elseif (in_array($status, ['approved','rejected','removed'], true)) {
        rotation_decided_card($review, $fields, $away, $leaving);
    }
    echo '</div></details>';
}

// what a moderator chose for a map of an approved package, or what became of it when an admin removed it
function rotation_decision_badge(string $choice): string
{
    return match ($choice) {
        'rotation'=>'<span class="badge ok">'.h(rot_label('In the rotation','Na mapliście')).'</span>',
        'files'=>'<span class="badge info">'.h(rot_label('Files installed','Zainstalowane pliki')).'</span>',
        'removed'=>'<span class="badge">'.h(rot_label('Removed','Usunięta')).'</span>',
        'back'=>'<span class="badge info">'.h(rot_label('Earlier version is back','Wróciła wcześniejsza wersja')).'</span>',
        'kept'=>'<span class="badge info">'.h(rot_label('Stayed on the server','Została na serwerze')).'</span>',
        default=>'<span class="badge">'.h(rot_label('Rejected','Odrzucona')).'</span>',
    };
}

// The end of the card of a decided package: what became of its removed files, and the buttons that take it off the list, put
// it back and remove the maps it still has on the server
function rotation_decided_card(array $review, string $fields, bool $away, bool $leaving): void
{
    if ($leaving) {
        echo '<p class="note info">'.site_icon('pending').' '.h(rot_label('Being removed: the game host first loads the list without the maps, then removes their files.',
            'Trwa usuwanie: serwer gry najpierw wczytuje listę bez tych map, a potem usuwa ich pliki.')).'</p>';
        return;
    }
    if (!empty($review['removed'])) rotation_removed_files(server_id(), $review);
    if ($review['status'] === 'removed') return;
    $buttons = (mod_may('mod_packs_off') ? '<form method="post">'.$fields.'<input type="hidden" name="ref" value="'.h($review['id']).'">'
        .($away ? '<button name="action" value="unshelve">'.site_icon('reset').h(rot_label('Put back on the list','Przywróć na listę'))
            : '<button name="action" value="shelve">'.site_icon('hidden').h(rot_label('Take off the list','Usuń z listy'))).'</button></form>' : '')
        .rotation_uninstall_form($review, $fields);
    if ($buttons !== '') echo '<div class="package-decision"><div>'.$buttons.'</div></div>';
}

// The button, with the password, that removes the maps an accepted package has on the server, or only its map $map; '' when
// it has none
function rotation_uninstall_form(array $review, string $fields, string $map = ''): string
{
    $sid = server_id();
    $maps = $map === '' ? rotation_package_installed($review) : [$map];
    if (!$maps || !mod_may('mod_packs_del')) return '';
    $one = count($maps) === 1;
    $name = static fn(int $id): string => (string)(registered_servers()[$id]['name'] ?? '#'.$id);
    $copies = array_keys(rotation_package_elsewhere($sid, $review, $maps));
    $text = ($one ? sprintf(rot_label('The map %s leaves the rotation and the server, with the files no other map uses.','Mapa %s zniknie z maplisty i z serwera, razem z plikami, których nie używa żadna inna mapa.'), $maps[0])
            : sprintf(rot_label('Maps: %s. They leave the rotation and the server, with the files no other map uses.','Mapy: %s. Znikną z maplisty i z serwera, razem z plikami, których nie używa żadna inna mapa.'), implode(', ', $maps)))
        .(array_intersect(array_map(static fn(string $m): string => 'maps/'.$m.'.pms', $maps), array_keys((array)($review['previous'] ?? [])))
            ? ' '.rot_label('A map this package replaced comes back in its earlier version.','Mapa, którą ta paczka zastąpiła, wróci w swojej wcześniejszej wersji.') : '')
        .($copies ? ' '.sprintf(rot_label('The same on: %s (this package went there too).','Tak samo na: %s (ta paczka trafiła też tam).'), implode(', ', array_map($name, $copies))) : '')
        .(!empty($review['origin']) ? ' '.sprintf(rot_label('On %s nothing changes.','Na serwerze %s nic się nie zmieni.'), $name((int)$review['origin'])) : '')
        .' '.sprintf(rot_label('Statistics and records stay, but the replays on a removed map will not play any more. The removed files can be downloaded here for %d days.',
            'Statystyki i rekordy zostaną, ale powtórek z usuniętej mapy nie da się już odtworzyć. Usunięte pliki będzie można stąd pobrać przez %d dni.'), ROTATION_REMOVED_DAYS);
    return '<form method="post"'.($map === '' ? '' : ' class="package-map-remove"').' data-title="'.h($map === '' ? rot_label('Remove the package with its maps?','Usunąć paczkę razem z mapami?')
            : sprintf(rot_label('Remove the map %s?','Usunąć mapę %s?'), $map)).'" data-confirm="'.h($text).'">'.$fields.'<input type="hidden" name="ref" value="'.h($review['id']).'">'
        .($map === '' ? '' : '<input type="hidden" name="map" value="'.h($map).'">').(is_admin() ? admin_reauth_guard() : '')
        .'<button class="'.($map === '' ? 'bad' : 'ghost').'" name="action" value="uninstall">'.site_icon('delete')
        .h($map !== '' ? rot_label('Remove the map','Usuń mapę') : ($one ? rot_label('Remove with its map','Usuń razem z mapą') : rot_label('Remove with its maps','Usuń razem z mapami'))).'</button></form>';
}

// how long the game host keeps the files of a removed package (tools/map_rotation.py REMOVED_DAYS)
const ROTATION_REMOVED_DAYS = 30;

// what became of the files of the removed maps of a package, and the archive of those that went
function rotation_removed_files(int $sid, array $review): void
{
    $gone = (array)$review['removed'];
    $kept = [];
    foreach ((array)($gone['kept'] ?? []) as $file => $why) {
        $kept[] = $file.' – '.match ($why) {
            'before'=>rot_label('the server had it before this package','serwer miał ten plik przed tą paczką'),
            'changed'=>rot_label('changed since the installation','zmieniono go po instalacji'),
            'backup'=>rot_label('the copy of its earlier version is gone','nie ma już kopii wcześniejszej wersji'),
            'package'=>rot_label('another accepted package has it too','ma go też inna przyjęta paczka'),
            'shared'=>rot_label('another server with shared map files has it','ma go inny serwer ze wspólnymi plikami map'),
            default=>rot_label('another map uses it','używa go inna mapa'),
        };
    }
    $files = (array)($gone['files'] ?? []);
    if ($files) rotation_review_paths(rot_label('Removed files','Usunięte pliki'), $files);
    if ($kept) rotation_review_paths(rot_label('Files that stayed on the server','Pliki, które zostały na serwerze'), $kept, true);
    $archive = rotation_dir($sid).'/removed/'.$review['id'].'.zip';
    if (is_file($archive)) {
        echo '<div class="package-decision"><div><a class="btn small" href="'.h(url(packages_page($sid)+['removed'=>$review['id']])).'">'.site_icon('download')
            .h(rot_label('Download the removed files (ZIP)','Pobierz usunięte pliki (ZIP)')).'</a><small class="dim">'
            .h(sprintf(rot_label('Kept until %s. Sent as a new package, it brings the maps back.','Do pobrania do %s. Wysłane jako nowa paczka przywrócą mapy.'),
                date('Y-m-d', (int)filemtime($archive) + ROTATION_REMOVED_DAYS * 86400))).'</small></div></div>';
    }
}

// the archive of the files that went with the package $ref, for an admin or a moderator who sees the packages
function rotation_removed_send(?string $dir, string $ref): void
{
    $file = $dir && preg_match('/^[a-f0-9]{32}$/D', $ref) ? @fopen($dir.'/removed/'.$ref.'.zip', 'rb') : false;
    if ($file === false) { page_error(404, t('not_found')); return; }
    ['size'=>$size, 'mtime'=>$at] = fstat($file);
    zip_download_headers('attachment; filename="maps-'.substr($ref, 0, 8).'.zip"', '"'.$ref.'-'.$at.'"', $size, [0, $size - 1]);
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') send_file_part($file, 0, $size, 3600);
}

// The maps an approved package has on the server; [] for any other package, and for one so old that its review does not say
// which files it brought
function rotation_package_installed(array $review): array
{
    if (($review['status'] ?? '') !== 'approved' || !is_array($review['changes'] ?? null)) return [];
    $decisions = (array)($review['decisions'] ?? []);
    return array_column(array_filter((array)($review['maps'] ?? []), static fn(array $m): bool => !empty($m['files']) && in_array($decisions[$m['name']] ?? '', ['rotation','files'], true)), 'name');
}

// The copies of a package of $sid its approval put on other servers that have some of the maps $maps there: [server =>
// numbers]. A copy names the server it came from, and its files are the same
function rotation_package_elsewhere(int $sid, array $review, array $maps): array
{
    static $copies = [];
    $files = static function (array $r): array {
        $sums = array_map(static fn($f): string => (string)($f['sha256'] ?? ''), (array)($r['files'] ?? []));
        ksort($sums);
        return $sums;
    };
    if (!isset($copies[$sid])) {
        $copies[$sid] = [];
        foreach (array_keys(rotation_other_servers($sid)) as $other) {
            $dir = (string)rotation_dir($other);
            foreach (rotation_review_index($dir) as $id => [, $state]) {
                $copy = $state === 'approved' ? read_json_file($dir.'/reviews/'.$id.'.json', [], 32) : [];
                if ((int)($copy['origin'] ?? 0) === $sid) $copies[$sid][] = [$other, (string)$id, $files($copy), rotation_package_installed($copy)];
            }
        }
    }
    $out = [];
    $mine = $files($review);
    foreach ($copies[$sid] as [$other, $id, $theirs, $there]) if ($theirs === $mine && array_intersect($maps, $there)) $out[$other][] = $id;
    return $out;
}

// Asks the game hosts to remove the maps of the approved package $ref of $sid (tools/map_rotation.py uninstall), or only its
// map $map: this one and those that got a copy of the package. The lead of shared map files goes last: it takes in again
// what another one still has. The number of the job of this server.
function rotation_package_uninstall(string $dir, int $sid, string $ref, string $map = ''): string
{
    $review = preg_match('/^[a-f0-9]{32}$/D', $ref) ? read_json_file($dir.'/reviews/'.$ref.'.json', [], 32) : [];
    $maps = rotation_package_installed($review);
    if ($map !== '') $maps = array_values(array_intersect($maps, [$map]));
    if (!$maps || isset(rotation_uninstalls($dir)[$ref])) rotation_input_error(rot_label('The submission changed. Refresh first.','Paczka zmieniła się. Odśwież stronę.'));
    $copies = rotation_package_elsewhere($sid, $review, $maps);
    foreach ([$sid, ...array_keys($copies)] as $server) {
        $played = server_live_map($server);
        if (in_array(mb_strtolower($played), array_map('mb_strtolower', $maps), true)) {
            rotation_input_error(sprintf(rot_label('%s is being played on %s right now. Try again after the map changes.','Na mapie %s trwa teraz gra (serwer %s). Spróbuj ponownie po zmianie mapy.'),
                $played, (string)(registered_servers()[$server]['name'] ?? '#'.$server)));
        }
    }
    $mates = map_files_members($sid);
    $after = [];
    $said = ['what'=>'uninstall', 'maps'=>$maps] + ($map !== '' ? ['one'=>1] : []);
    foreach ($copies as $server => $refs) foreach ($refs as $copy) {
        $job = rotation_queue((string)rotation_dir($server), ['action'=>'uninstall', 'ref'=>$copy, 'maps'=>$maps]);
        rotation_log($server, $said + ['ref'=>$copy, 'from'=>$sid, 'job'=>$job]);
        if (in_array($server, $mates, true)) $after[] = [$server, $job];
    }
    $id = rotation_queue($dir, ['action'=>'uninstall', 'ref'=>$ref, 'maps'=>$maps] + ($after ? ['after'=>$after] : []));
    rotation_log($sid, $said + ['ref'=>$ref, 'job'=>$id] + ($copies ? ['to'=>array_keys($copies)] : []));
    return $id;
}

// The choice for each map of an approved package, by the maps of its review: the rotation, its files
// only, or left out (rotation_review_card)
function rotation_package_choices(string $dir, string $ref): array
{
    $review = read_json_file($dir.'/reviews/'.$ref.'.json', [], 16);
    $maps = array_values((array)($review['maps'] ?? []));
    if (!$maps || ($review['status'] ?? '') !== 'pending') {
        rotation_input_error(rot_label('The submission changed. Refresh first.','Paczka zmieniła się. Odśwież stronę.'));
    }
    $posted = is_array($_POST['map'] ?? null) ? $_POST['map'] : [];
    $choices = [];
    $missing = $update = false;
    foreach ($maps as $i=>$map) {
        $choice = $posted[$i] ?? 'skip';
        if (!is_string($choice) || !in_array($choice, ['rotation','files','skip'], true)) rotation_input_error(t('adm_bad_action'));
        $choices[(string)$map['name']] = $choice;
        // a map with missing files, and one that replaces an installed map, go in only with the confirmation under the maps
        if ($choice !== 'skip' && !empty($map['missing'])) $missing = true;
        if ($choice !== 'skip' && !empty($map['update'])) $update = true;
    }
    if (!array_diff($choices, ['skip'])) {
        rotation_input_error(rot_label('Choose at least one map to install, or reject the package.','Wybierz co najmniej jedną mapę do instalacji albo odrzuć paczkę.'));
    }
    if ($update && !mod_may('mod_packs_swap')) {
        rotation_input_error(rot_label('Only an admin may accept a map that replaces an installed one.','Mapę, która zastąpi zainstalowaną, może przyjąć tylko admin.'));
    }
    if ($missing && !isset($_POST['confirm_missing'])) {
        rotation_input_error(rot_label('Confirm installing the chosen maps without their missing files.','Potwierdź instalację wybranych map bez brakujących plików.'));
    }
    if ($update && !isset($_POST['confirm_updates'])) {
        rotation_input_error(rot_label('Confirm replacing the installed maps with the chosen ones.','Potwierdź zastąpienie zainstalowanych map wybranymi.'));
    }
    return $choices;
}

// The other servers of the site with a rotation (where an approved package can go too)
function rotation_other_servers(int $sid): array
{
    $out = [];
    foreach (registered_servers() as $id=>$server) if ($id !== $sid && rotation_dir($id)) $out[$id] = $server['name'];
    return $out;
}

// The chosen maps of an approved package on the other servers the moderator ticked: each gets its own
// copy of the package, which its game host checks as a new submission and installs without its rotation
// (tools/map_rotation.py install_copy). Made before the approval is queued: the approval removes the package.
function rotation_package_copies(string $dir, int $sid, string $ref, array $choices): array
{
    $wanted = array_unique(array_map('intval', array_filter(is_array($_POST['servers'] ?? null) ? $_POST['servers'] : [], 'is_scalar')));
    $others = rotation_other_servers($sid);
    $wanted = array_values(array_filter($wanted, static fn(int $id): bool => isset($others[$id])));
    if (!$wanted) return [];
    $archive = $dir.'/inbox/'.$ref.'.zip';
    if (!is_file($archive)) rotation_input_error(rot_label('The submission changed. Refresh first.','Zgłoszenie zmieniło się. Odśwież stronę.'));
    $maps = array_map(static fn(string $c): string => $c === 'skip' ? 'skip' : 'files', $choices);
    // the moderator's confirmation of missing files goes with the copy (its maps go in without them there too), and to the
    // servers with shared map files the one of replaced maps: they take no packages of their own to replace theirs later
    $all = ['maps'=>$maps] + (isset($_POST['confirm_missing']) ? ['confirm_missing'=>true] : []);
    $mates = isset($_POST['confirm_updates']) ? map_files_members($sid) : [];
    // All of them or none. Every copy is made before any is queued (a copy without its job is nothing the game host
    // reads), a failure takes back what this try made, and a copy has a name made of the package, the server and the
    // choice: the game host refused the approval, and the next one with the same choice queues each server once.
    $staged = [];
    $sent = [];
    $known = [];
    try {
        foreach ($wanted as $other) {
            $target = (string)rotation_dir($other);
            $order = $all + (in_array($other, $mates, true) ? ['confirm_updates'=>true] : []);
            // a copy that failed there may be sent again, under a new name: a job with an answer is not done twice
            for ($try = 0; $try < 10; $try++) {
                $id = rotation_package_copy_id($ref, $sid, $other, $order, $try);
                $state = rotation_job_state($target, $id)['status'];
                if ($state !== 'error') break;
            }
            // an earlier choice that still waits there makes way for this one
            foreach (rotation_package_copies_waiting($target, $ref) as $old) if ($old !== $id) rotation_package_copies_undo([$other => $old]);
            // sent by an earlier try (waiting, taken or done): once is enough, and it belongs to this approval
            if ($state !== 'gone') {
                $known[$other] = $id;
                continue;
            }
            $made = false;
            if (!is_file($target.'/inbox/'.$id.'.zip')) {
                // a partial copy has no name the game host reads: it gets its name when it is whole
                $part = $target.'/inbox/.'.$id.'.part';
                if (!@copy($archive, $part) || !@rename($part, $target.'/inbox/'.$id.'.zip')) {
                    @unlink($part);
                    rotation_input_error(sprintf(rot_label('The package could not be copied to %s.','Nie udało się skopiować paczki na serwer %s.'), $others[$other]));
                }
                $made = true;
            }
            $staged[$other] = [$target, $id, $made, $order];
        }
        foreach ($staged as $other => [$target, $id, , $order]) {
            rotation_queue($target, ['action'=>'install', 'ref'=>$id, 'origin'=>$sid, 'source'=>$ref] + $order, $id);
            $sent[$other] = $id;
        }
    } catch (Throwable $e) {
        rotation_package_copies_undo($sent + $known);
        foreach ($staged as $other => [$target, $id, $made]) {
            if ($made && !isset($sent[$other])) @unlink($target.'/inbox/'.$id.'.zip');
        }
        throw $e;
    }
    foreach ($sent as $other => $id) {
        rotation_log($other, ['what'=>'install', 'ref'=>$id, 'from'=>$sid, 'server'=>$other, 'maps'=>array_slice(array_keys(array_diff($maps, ['skip'])), 0, 40)]);
    }
    return $sent + $known;
}

// the name of the copy of package $ref of server $sid for server $other with the choice $order: the same whenever the same
// is asked for, another one after each failure of it there ($try)
function rotation_package_copy_id(string $ref, int $sid, int $other, array $order, int $try = 0): string
{
    ksort($order['maps']);
    return substr(hash('sha256', 'package-copy|' . $ref . '|' . $sid . '|' . $other . '|' . json_encode($order) . '|' . $try), 0, 32);
}

// the copies of package $ref still waiting in the inbox of another server
function rotation_package_copies_waiting(string $target, string $ref): array
{
    $out = [];
    foreach ((array)glob($target.'/inbox/*.json') as $file) {
        $job = read_json_file((string)$file, [], 8);
        if (($job['action'] ?? '') === 'install' && ($job['source'] ?? '') === $ref) $out[] = basename((string)$file, '.json');
    }
    return $out;
}

// Takes back the copies of a package queued for other servers ([server => id]) whose game host has not taken them yet:
// the approval they belong to did not go through, or chose other maps since. A job taken already ('.work') stays.
function rotation_package_copies_undo(array $sent): void
{
    foreach ($sent as $other => $id) {
        $target = rotation_dir((int) $other);
        if ($target === null || !preg_match('/^[a-f0-9]{32}$/D', (string) $id)) continue;
        if (@unlink($target.'/inbox/'.$id.'.json')) @unlink($target.'/inbox/'.$id.'.zip');
    }
}

function rotation_review_paths(string $label, array $paths, bool $open = false): void
{
    echo '<details class="package-paths"'.($open?' open':'').'><summary>'.h($label).' ('.count($paths).')</summary><ul>';
    foreach ($paths as $path) echo '<li>'.h($path).'</li>';
    echo '</ul></details>';
}

function rotation_review_manifest(array $review): void
{
    $groups = [];
    foreach ($review['files'] as $name=>$file) $groups[dirname($name)][$name] = $file['bytes'];
    ksort($groups);
    $sizes = [];
    if (isset($review['zip_bytes'])) $sizes[] = 'ZIP '.rotation_size($review['zip_bytes']);
    $sizes[] = rotation_size($review['bytes']).' '.rot_label('unpacked','po rozpakowaniu');
    echo '<details class="package-paths"><summary>'.h(rot_label('Files in package','Pliki w paczce')).' ('.count($review['files']).')</summary>'
        .'<p class="small dim">'.h(implode(' · ', $sizes)).'</p>';
    foreach ($groups as $dir=>$members) {
        echo '<details class="package-folder"><summary><code>'.h($dir).'/</code> ('.count($members).')</summary><ul>';
        foreach ($members as $name=>$bytes) echo '<li><span>'.h(basename($name)).'</span><small>'.h(rotation_size($bytes)).'</small></li>';
        echo '</ul></details>';
    }
    echo '</details>';
}
