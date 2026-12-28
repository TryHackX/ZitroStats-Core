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

// $dir and $sid: the server that takes the package (7.12.1: the lead of shared map files, map_files_upload_targets);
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
        // 7.5.0: the package goes on the signed-in member's page (lib/uploads.php)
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

// 7.12.1: the note of the admin's pages of a shared server that is not the lead (Map rotation -> Upload policy, Map
// submissions): its packages go to the lead, under the lead's upload policy; $tab and $anchor: the lead's page linked
function rotation_lead_note(int $sid, string $tab, string $anchor = ''): string
{
    $lead = map_files_upload_target($sid);
    if ($lead === $sid) return '';
    $name = (string) (registered_servers()[$lead]['name'] ?? '#'.$lead);
    return '<p class="note info rotation-lead-note">'.site_icon('link').' '.h(t($tab === 'submissions' ? 'up_lead_queue' : 'up_lead_policy', $name))
        .' <a href="'.h(url(['p'=>'admin','a'=>$tab,'s'=>$lead]).$anchor).'">'.h(t('up_lead_open', $name)).'</a></p>';
}

// 7.12.1: the server that holds the package of a receipt of this browser, when the servers $sids of the page send their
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
        // 7.17.1: a package the check refused, removed from the list later (tools/map_rotation.py expire_reviews)
        elseif (($job['outcome'] ?? '') === 'invalid_removed') $status = 'invalid';
    }
    $message = match ($status) {
        'waiting'=>rot_label('The game host will check the maps, assets and installed versions.','Serwer gry sprawdzi mapy, pliki zasobów i zainstalowane wersje.'),
        'pending'=>empty($record['blocked_reason'])
            ? rot_label('The package passed validation and is waiting for a moderator.','Paczka przeszła walidację i czeka na decyzję moderatora.')
            : rotation_issue_label($record['blocked_reason']),
        'approved'=>rot_label('A moderator approved the installation.','Moderator zatwierdził instalację.'),
        'rejected'=>rot_label('A moderator declined this submission.','Moderator odrzucił zgłoszenie.'),
        'duplicate_removed'=>rot_label('This repeated submission was removed.','Powtórzone zgłoszenie usunięto.'),
        'failed'=>rot_label('The host could not inspect the submission. Give its number to a moderator.','Serwer nie ukończył weryfikacji. Przekaż numer zgłoszenia moderatorowi.'),
        // 7.17.1: the sender reads the reason of the check too (with the file it comes from)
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

// A submitted package for the moderator (7.4.0: a decision for each map). $others: the other servers of the
// site with a rotation, where the chosen maps can be installed too (without their rotation).
// $sender: who sent it signed in (uploads_senders(), 7.5.0), $time: when its review last changed
function rotation_review_card(array $review, string $fields, array $registered, array $others = [], ?array $sender = null, int $time = 0): void
{
    $maps = (array)$review['maps'];
    $status = (string)$review['status'];
    $duplicate = rotation_duplicate($review) !== '';
    if ($duplicate) $status='duplicate';
    $tone = match ($status) { 'approved'=>'ok', 'invalid','rejected'=>'bad', 'pending'=>'info', default=>'warn' };
    // 7.17.1: a package is named by its maps (a package the check refused by the maps it found), and its number tells
    // packages of the same maps apart (every package is kept under its own number, whatever the name of its ZIP)
    $names = $maps ? array_values(array_filter(array_column($maps, 'name'), 'is_string'))
        : array_values(array_filter((array)($review['found'] ?? []), 'is_string'));
    $number = '#'.substr($review['id'], 0, 8);
    $title = $names[0] ?? $number;
    if (count($names)>1) $title .= ' +'.(count($names)-1);
    $zipSize = isset($review['zip_bytes']) ? '<small class="dim">'.h(rotation_size($review['zip_bytes'])).'</small>' : '';
    // a package a moderator approved on another server of the site (7.4.0)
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
    echo '<details class="package-review"><summary><strong>'.h($title).'</strong>'.$zipSize.'<span class="badge '.$tone.'">'.h(rotation_status_label($status)).'</span></summary>'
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
        // 7.17.1: the reason in the page's language, with the file it comes from. 7.17.2: a reason the line above words
        // already (a conflict, missing files of an older worker's review) is not said again in English
        $worded = in_array($blocked ?: ($review['reason'] ?? ''), ['conflict','missing','installed','pending'], true);
        if (!$duplicate && !$worded && !empty($review['error'])) echo '<p class="small dim package-error">'.h(map_check_error_text((string)$review['error'])).'</p>';
    }
    $installing = !empty($review['installing']);
    $deciding = $status==='pending' && !$blocked;
    $form = 'package-'.$review['id'];
    $decided = (array)($review['decisions'] ?? []);
    $updates = false;
    $missingAny = false;
    foreach ($maps as $i=>$map) {
        // 7.17.2: a map with missing files can go in without them after a look (confirm_missing under the maps,
        // tools/map_rotation.py); a conflicting file still keeps a map out
        $conflict = !empty($map['conflicts']);
        $missing = !$conflict && !empty($map['missing']);
        $problem = $conflict || !empty($map['missing']);
        $missingAny = $missingAny || $missing;
        $updates = $updates || (!$conflict && !empty($map['update']));
        // 7.17.2: only a map that cannot go in is dimmed (one with missing files can, after a look)
        echo '<div class="package-map'.($conflict ? ' has-problem' : ($missing ? ' has-missing' : '')).'">';
        if (!empty($map['thumb'])) {
            $thumb = '<img class="thumb" loading="lazy" decoding="async" width="104" height="78" alt="" src="'
                .h(url(['p'=>'maplist','s'=>server_id(),'image'=>$map['thumb']])).'">';
            echo map_preview_link($map['name'],server_id(),$thumb,$review['id']);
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
            .(!empty($map['update']) ? ' <span class="badge warn">'.h(rot_label('Replaces the installed map','Zastąpi zainstalowaną mapę')).'</span>' : '')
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
        // 7.17.1: bytes after the waypoints, which the game never reads, are cut at installation (tools/map_assets.py)
        $trailer = (int)($map['trailer'] ?? 0);
        if ($trailer > 0) {
            echo '<p class="package-clean">'.site_icon('clean').h(sprintf(rot_label('Installed without %s of extra data at the end of the file, which the game does not read',
                'Instalacja bez %s zbędnych danych na końcu pliku, których gra nie czyta'), $trailer < 1024 ? $trailer.' B' : rotation_size($trailer))).'</p>';
        }
        if ($missing && $deciding) {
            echo '<p class="package-missing-note">'.site_icon('flag').h(rot_label('Files are missing (listed below). You can install the map without them: choose it and confirm under the maps. The preview shows the default texture of the game in place of a missing one.',
                'Brakuje plików (lista niżej). Możesz zainstalować mapę bez nich: wybierz ją i potwierdź pod mapami. Podgląd pokazuje w miejscu brakującej tekstury domyślną teksturę gry.')).'</p>';
        }
        echo '</div>';
        if ($deciding) {
            // the map's choice belongs to the decision form below (form=); a map with missing files starts as left out
            echo '<fieldset class="package-choice"><legend class="sr-only">'.h(sprintf(rot_label('Decision: %s','Decyzja: %s'), $map['name'])).'</legend>';
            foreach (['rotation'=>rot_label('Rotation','Do maplisty'), 'files'=>rot_label('Files only','Tylko pliki'), 'skip'=>rot_label('Reject','Odrzuć')] as $value=>$label) {
                $off = $conflict && $value!=='skip';
                $on = $problem ? $value==='skip' : $value==='rotation';
                echo '<label><input type="radio" form="'.h($form).'" name="map['.$i.']" value="'.$value.'"'.($on ? ' checked' : '').($off ? ' disabled' : '')
                    .($missing && $value!=='skip' ? ' data-missing' : '').(!empty($map['update']) && $value!=='skip' ? ' data-update' : '').'>'
                    .'<span>'.h($label).'</span></label>';
            }
            echo '</fieldset>';
        }
        echo '</div>';
        if (!empty($map['missing'])) rotation_review_paths(sprintf(rot_label('Missing assets of %s','Brakujące zasoby: %s'), $map['name']), $map['missing']);
        if (!empty($map['conflicts'])) rotation_review_paths(sprintf(rot_label('Conflicting files of %s','Konflikty plików: %s'), $map['name']), $map['conflicts']);
    }
    if (!$perMap && !empty($review['conflicts'])) rotation_review_paths(rot_label('Conflicting files','Konflikty plików'), $review['conflicts']);
    if (!empty($review['unused'])) rotation_review_paths(rot_label('Files no map uses (left out)','Pliki nieużywane przez mapy (pominięte)'), $review['unused']);
    // 7.17.1: files that are no map and no game image (the lists and README of Map Packer) are left out
    if (!empty($review['skipped'])) {
        $skipped = array_values(array_filter((array)$review['skipped'], 'is_string'));
        $more = max(0, (int)($review['skipped_total'] ?? 0) - count($skipped));
        rotation_review_paths(rot_label('Other files of the ZIP (left out)','Inne pliki ZIP-a (pominięte)'), $more ? array_merge($skipped, ['… +'.$more]) : $skipped);
    }
    if (!empty($review['updates'])) rotation_review_paths(rot_label('Maps to replace','Mapy do zastąpienia'), $review['updates'], true);
    // of a package rejected after its installation had stopped halfway
    if (!empty($review['left'])) rotation_review_paths(rot_label('Files that stayed on the server','Pliki, które zostały na serwerze'), (array)$review['left'], true);
    if (!empty($review['files'])) rotation_review_manifest($review);
    if (($duplicate || $status==='invalid') && !$installing) {
        // a package the check refused goes from the list the same way
        echo '<form method="post" class="package-decision">'.$fields.'<input type="hidden" name="ref" value="'.h($review['id']).'">'
            .'<div><button class="ghost" name="action" value="deduplicate">'.site_icon('delete')
            .h($duplicate ? rot_label('Remove duplicate','Usuń duplikat') : rot_label('Remove from the list','Usuń z listy')).'</button>'
            .' <small class="dim">'.h($duplicate ? rot_label('A repeated package leaves the list by itself after a week.','Powtórzona paczka sama zniknie z listy po tygodniu.')
                : rot_label('A refused package leaves the list by itself after a week.','Odrzucona paczka sama zniknie z listy po tygodniu.')).'</small>'
            .'</div></form>';
    } elseif ($status==='pending') {
        echo '<form method="post" class="package-decision" id="'.h($form).'">'.$fields.'<input type="hidden" name="ref" value="'.h($review['id']).'">';
        if ($deciding) {
            // both are required only while a map they are about is chosen (assets/app.js; the approval checks them too)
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
        echo '<button name="action" value="reject" formnovalidate>'.site_icon('reject').h(rot_label('Reject package','Odrzuć paczkę')).'</button>'
            .($installing ? ' <small class="dim">'.h(rot_label('The installation stopped halfway. After a rejection the files already copied stay on the server.',
                'Instalacja przerwała się w połowie. Po odrzuceniu pliki, które zdążyły się skopiować, zostaną na serwerze.')).'</small>' : '');
        echo '</div></form>';
    }
    echo '</div></details>';
}

// what a moderator chose for a map of an approved package
function rotation_decision_badge(string $choice): string
{
    return match ($choice) {
        'rotation'=>'<span class="badge ok">'.h(rot_label('In the rotation','Na mapliście')).'</span>',
        'files'=>'<span class="badge info">'.h(rot_label('Files installed','Zainstalowane pliki')).'</span>',
        default=>'<span class="badge">'.h(rot_label('Rejected','Odrzucona')).'</span>',
    };
}

// The choice for each map of an approved package (7.4.0), by the maps of its review: the rotation, its files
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

// The chosen maps of an approved package on the other servers the moderator ticked (7.4.0): each gets its own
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
