<?php
// The panel's page of the game servers (a=servers): the list, adding and changing one, who may upload maps to it, the shared
// map files. Loaded by pages/admin.php.
declare(strict_types=1);

function admin_servers(): void
{
    $target=['p'=>'admin','a'=>'servers','s'=>server_id()];
    $registry = registered_servers();
    $edit = get_int('edit');
    $entry = $registry[$edit] ?? null;
    $showForm = $entry !== null || get_int('add') === 1;
    $idValue = $entry ? (string)$edit : '';
    $name = $entry['name'] ?? '';
    $mode = $entry['mode'] ?? 'climb';
    $address = $entry['address'] ?? '';
    $error = '';
    // the buttons of the card of the shared map files (lib/map_files.php), before the save of a server
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array(post_str('action',8), ['shcheck','shlink','shstop'], true)) {
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
        } else {
            try {
                map_files_post(post_str('action',8), $registry);
            } catch (Throwable $e) {
                error_log($e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url($target).'#map-files');
    }
    // who may upload maps to a server, from its row (the limits stay: Admin → Map rotation of the server);
    // and whether its map files are shared, with one Save a row (only what changed is written and logged)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && post_str('action',8) === 'uploads') {
        $sid = (int) post_str('sid',10);
        $group = post_str('group',8);
        $files = post_str('files',8);
        $groups = rotation_upload_groups();
        if (!csrf_ok()) {
            flash('bad', t('form_expired'));
        } elseif (!isset($registry[$sid]) || rotation_dir($sid) === null || !isset($groups[$group]) || !in_array($files, ['', 'own', 'shared'], true)) {
            flash('bad', t('adm_bad_action'));
        } else {
            try {
                $done = [];
                $policy = rotation_policy($sid);
                if ((string) $policy['group'] !== $group) {
                    $policy = ['group'=>$group] + $policy;
                    write_site_file('map-uploads-'.$sid.'.json', json_encode($policy, JSON_THROW_ON_ERROR));
                    rotation_log($sid, ['what'=>'policy','detail'=>$policy]);
                    $done[] = t('srv_uploads').': '.$groups[$group];
                }
                if ($files !== '' && map_files_worker_ok($sid) && map_files_set($sid, $files === 'shared')) {
                    $done[] = t($files === 'shared' ? 'mf_saved_shared' : 'mf_saved_own');
                }
                flash('ok', $done ? t('srv_row_saved', $registry[$sid]['name'], implode(', ', $done)) : t('srv_row_same', $registry[$sid]['name']));
            } catch (Throwable $e) {
                error_log($e->getMessage());
                flash('bad', t('failed'));
            }
        }
        redirect(url($target).'#server-form');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $showForm = true;
        $idValue = post_str('server_id',10);
        $name = post_str('name',65);
        $mode = post_str('mode',12);
        $address = post_str('address',300);
        if (!csrf_ok()) {
            http_response_code(403);
            $error = t('form_expired');
        } else {
            try {
                $id=filter_var($idValue,FILTER_VALIDATE_INT);
                save_server_entry($id ?: 0,$name,$mode,$edit,$address);
                flash('ok', t('server_saved'));
                redirect(url($target));
            } catch (InvalidArgumentException $e) {
                http_response_code(422);
                $error = $e->getMessage();
            } catch (Throwable $e) {
                error_log($e->getMessage());
                http_response_code(500);
                $error = t('failed');
            }
        }
    }
    page_head(t('network_servers'),'admin');
    admin_tabs('servers');
    echo '<div class="registry-page">';
    echo '<header class="registry-heading"><h1>'.site_icon('server').h(t('network_servers')).' <small>'.count($registry).'</small></h1>';
    echo head_tools(!$showForm || $entry ? '<a class="btn registry-add" href="'.h(url($target+['add'=>1]).'#registry-editor').'">'.site_icon('add').h(t('server_add')).'</a>' : '');
    echo '</header><section class="card registry" id="server-form"><div class="scroll"><table class="list sortable" aria-label="'.h(t('registered_list')).'"><thead><tr><th scope="col">ID</th><th scope="col">'.h(t('name')).'</th><th scope="col" class="registry-mode-col">'.h(t('mode')).'</th>'
        .'<th scope="col" class="registry-uploads-col">'.h(t('srv_uploads')).'</th><th scope="col" class="registry-files-col" title="'.h(t('mf_col_help')).'">'.h(t('mf_col')).'</th></tr></thead><tbody>';
    $groups = rotation_upload_groups();
    foreach ($registry as $id=>$server) {
        $current = (int)$id === $edit;
        $label = t('registry_edit').' '.$server['name'];
        echo '<tr'.($current?' class="editing"':'').'><td>'.(int)$id.'</td><td><a class="registry-edit" href="'.h(url($target+['edit'=>$id]).'#registry-editor').'" aria-label="'.h($label).'"'.($current?' aria-current="true"':'').'>'
            .h($server['name']).site_icon('edit').'</a></td><td><span class="mode" title="'.h(server_mode_label($server['mode'])).'">'.h(strtoupper($server['mode'])).'</span></td>';
        // who may upload maps; a server without a folder of its rotation has no uploads
        if (rotation_dir((int)$id) === null) {
            echo '<td class="registry-uploads-cell" data-label="'.h(t('srv_uploads')).'" data-v="'.h(t('srv_uploads_none')).'"><span class="dim small">'.h(t('srv_uploads_none')).'</span></td>'
                .'<td class="registry-files-cell" data-label="'.h(t('mf_col')).'" data-v="-"><span class="dim small">-</span></td></tr>';
            continue;
        }
        $group = (string) rotation_policy((int)$id)['group'];
        $options = '';
        foreach ($groups as $k=>$glabel) $options .= '<option value="'.$k.'"'.($group===$k?' selected':'').'>'.h($glabel).'</option>';
        // the row's form and its Save at the end of the row; the select of the uploads belongs to it (form=)
        $form = 'srv-row-'.(int)$id;
        $save = t('srv_row_save', $server['name']);
        $files = map_files_cell((int)$id, (string)$server['name'], $form);
        $filesValue = map_files_worker_ok((int)$id) ? t(in_array((int)$id, map_files_shared(), true) ? 'mf_shared' : 'mf_own') : '-';
        // a shared server that is not the lead sends its packages to the lead, under the lead's policy
        $lead = map_files_upload_target((int)$id);
        echo '<td class="registry-uploads-cell" data-label="'.h(t('srv_uploads')).'" data-v="'.h($groups[$group] ?? $group).'"><div class="registry-uploads">'
            .'<select name="group" form="'.$form.'" aria-label="'.h(t('srv_uploads').': '.$server['name']).'">'.$options.'</select>'
            .'<a href="'.h(url(['p'=>'admin','a'=>'maplist','s'=>(int)$id]).'#upload-policy').'">'.h(t('srv_uploads_limits')).'</a></div>'
            .($lead !== (int)$id ? '<small class="dim registry-uploads-lead">'.site_icon('link').' '.h(t('srv_uploads_lead', (string)($registry[$lead]['name'] ?? '#'.$lead))).'</small>' : '').'</td>'
            .'<td class="registry-files-cell" data-label="'.h(t('mf_col')).'" data-v="'.h($filesValue).'"><form method="post" class="registry-uploads registry-row-form" id="'.$form.'" action="'.h(url($target)).'">'.csrf_field()
            .'<input type="hidden" name="action" value="uploads"><input type="hidden" name="sid" value="'.(int)$id.'">'.$files
            .'<button type="submit" class="small" title="'.h($save).'" aria-label="'.h($save).'">'.site_icon('save').'</button></form></td></tr>';
    }
    echo '</tbody></table></div>';
    if ($showForm) {
        echo '<section class="registry-editor" id="registry-editor" aria-labelledby="registry-editor-title"><h2 id="registry-editor-title">'.site_icon($entry ? 'edit' : 'add').h(t($entry ? 'server_edit' : 'server_add')).'</h2>';
        if ($error !== '') echo '<p role="alert" class="note bad">'.h($error).'</p>';
        echo '<form class="registry-form" method="post" action="'.h(url($target+($entry?['edit'=>$edit]:['add'=>1])).'#registry-editor').'">'.csrf_field()
            .'<label>ServerID <input required type="number" min="1" max="65535" aria-describedby="server-id-help" name="server_id" '.($entry?'readonly ':'').'value="'.h($entry ? (string)$edit : $idValue).'"></label>'
            .'<label>'.h(t('name')).' <input required maxlength="64" name="name" value="'.h($name).'"></label><label>'.h(t('mode')).' <select name="mode">';
        foreach (SERVER_MODE_GROUPS as $group => $modes) {
            echo '<optgroup label="'.h(t('server_modes_'.$group)).'">';
            foreach ($modes as $m) echo '<option value="'.$m.'"'.($mode===$m ? ' selected' : '').'>'.h(server_mode_label($m)).'</option>';
            echo '</optgroup>';
        }
        echo '</select></label><p class="registry-mode-help dim small">'.h(t('server_mode_help')).'</p>'
            .'<label class="registry-address">'.h(t('server_address')).' <input maxlength="259" name="address" placeholder="203.0.113.5:23073" spellcheck="false" autocomplete="off" aria-describedby="server-address-help" value="'.h($address).'"></label>'
            .'<p class="registry-mode-help dim small" id="server-address-help">'.h(t('server_address_help')).'</p><div class="registry-actions"><button class="primary">'.site_icon('save').h(t('save_server')).'</button>'
            .'<a class="btn" href="'.h(url($target)).'">'.h(t('registry_cancel')).'</a></div></form></section>';
    }
    echo '<div class="registry-help"><p class="server-id-note" id="server-id-help">'.h(t('server_find_id')).' <code>scripts/ZitroStats-Core/settings.ini</code> · <code>[MySQL] → ServerID</code></p>'
        .'<details><summary>'.h(t('server_config_help')).'</summary><p>'.h(t('server_id_example')).'</p><p>'.h(t('server_setup')).'</p></details></div></section>';
    // the shared map files, while two servers or more share them
    echo map_files_card($registry, $target).'</div>';
    page_foot();
}
