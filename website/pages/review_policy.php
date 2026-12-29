<?php
// The panel's page of the rule which runs wait for an admin (a=rules): the rule in force, a new one sent to the game. The
// rule itself in words: lib/run_review.php.
declare(strict_types=1);

function review_policy_value(mixed $mode, mixed $seconds): ?string
{
    if (!in_array($mode, REVIEW_POLICY_MODES, true)) return null;
    if ($mode === 'manual' || $mode === 'legacy') return $mode.':0';
    if (!is_string($seconds) || !preg_match('/^\d{1,5}(?:[.,]\d{1,3})?$/D', trim($seconds))) return null;
    $seconds = (float)str_replace(',', '.', trim($seconds));
    return $seconds <= 86400 ? $mode.':'.(int)round($seconds * 60) : null;
}

function review_policy_pending(int $sid): ?array
{
    return row("SELECT value,created_at FROM zs_climb_decisions WHERE server_id=? AND applied_at IS NULL AND run_id=0 AND action='policy' ORDER BY id DESC LIMIT 1",[$sid]);
}

function queue_review_policy(int $sid, string $value, string $previous): array
{
    $lock = 'zs-policy-'.substr(hash('sha256',cfg('db')['name'].'/'.$sid),0,48);
    if ((int)val('SELECT GET_LOCK(?,2)',[$lock]) !== 1) return [503,t('failed')];
    try {
        $active = review_policy_active($sid);
        if (!$active || !$active['editable']) return [403,t($active ? 'review_game_only' : 'review_old_server')];
        if (review_policy_pending($sid)) return [409,t('review_already_queued')];
        $current = $active['mode'].':'.(int)$active['ticks'];
        if ($value === $current) return [200,t('adm_maps_nothing')];
        if ($previous !== $current) return [409,t('review_policy_changed')];
        insert_decision(0,'policy','','',$value);
        return [202,t('review_policy_sent')];
    } finally {
        val('SELECT RELEASE_LOCK(?)',[$lock]);
    }
}

// the card of the choice where to go after a verdict (lib/run_review.php review_after)
function review_after_card(string $target): string
{
    $html = '<section class="card review-policy" id="after"><header><h2>'.site_icon('list').h(t('review_after_title')).'</h2></header>'
        .'<form method="post" class="policy-form" action="'.h($target).'#after">'.csrf_field().'<input type="hidden" name="op" value="after">'
        .'<fieldset class="policy-fields"><legend>'.h(t('review_after_legend')).'</legend><div class="policy-options">';
    foreach (REVIEW_AFTER as $after) {
        $html .= '<label class="policy-choice"><input type="radio" name="after" value="'.$after.'"'.(review_after() === $after ? ' checked' : '').'><span>'
            .h(t('review_after_'.$after)).'</span></label>';
    }
    return $html.'</div></fieldset><p class="dim small">'.h(t('review_after_note')).'</p><div class="policy-actions"><button type="submit" class="primary">'
        .site_icon('save').h(t('review_after_save')).'</button></div></form></section>';
}

function admin_review_policy(): void
{
    $sid = server_id();
    $target = url(['p'=>'admin','a'=>'rules','s'=>$sid]);
    $error = '';
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $desired = review_policy_value($_POST['mode'] ?? null, $_POST['seconds'] ?? null);
        if (!csrf_ok()) {
            http_response_code(403);
            $error = t('form_expired');
        } elseif (post_str('op',8) === 'after') {
            $after = post_str('after',8);
            if (in_array($after, REVIEW_AFTER, true)) {
                write_site_file('reviews.json', json_encode(['after' => $after], JSON_THROW_ON_ERROR));
                flash('ok',t('review_after_saved'));
                redirect($target.'#after');
            }
            http_response_code(422);
            $error = t('adm_bad_action');
        } elseif ($desired === null) {
            http_response_code(422);
            $error = t('review_invalid');
        } else {
            [$code,$message] = queue_review_policy($sid,$desired,post_str('previous',32));
            if ($code < 300) {
                flash($code === 202 ? 'ok' : 'info',$message);
                redirect($target);
            }
            http_response_code($code);
            $error = $message;
        }
    }
    $active = review_policy_active($sid);
    page_head(t('review_rules'),'admin');
    admin_tabs('rules');
    echo '<h1>'.site_icon('filters').h(t('review_rules')).' <span class="dim">'.h(server_name()).'</span></h1>';
    if ($error !== '') echo '<p class="note bad" role="alert">'.h($error).'</p>';
    if (!$active) {
        echo '<p class="card">'.h(t('review_old_server')).'</p>'.review_after_card($target);
        page_foot();
        return;
    }
    $current = $active['mode'].':'.(int)$active['ticks'];
    $pending = review_policy_pending($sid);
    $disabled = $pending || !$active['editable'] ? ' disabled' : '';
    $formMode = $active['mode'];
    $formSeconds = review_policy_seconds((int)$active['ticks']);
    if (http_response_code() === 422 && in_array($_POST['mode'] ?? null, REVIEW_POLICY_MODES, true)) {
        $formMode = $_POST['mode'];
        $formSeconds = post_str('seconds',9);
    }
    echo '<section class="card review-policy"><header><h2>'.site_icon('review').h(t('review_auto')).'</h2>'
        .'<p class="dim">'.h(t('review_current',review_policy_summary($current))).'</p></header>';
    if ($pending) {
        echo '<div class="note info" role="status">'.h(t('adm_waiting')).' · '.h(review_policy_summary((string)$pending['value']))
            .' · '.h(fmt_date($pending['created_at'])).' <a href="'.h($target).'">'.h(t('adm_refresh_status')).'</a></div>';
    } elseif (!$active['editable']) {
        echo '<p class="note warn">'.h(t('review_game_only')).'</p>';
    }
    echo '<form method="post" class="policy-form" action="'.h($target).'">'.csrf_field()
        .'<input type="hidden" name="previous" value="'.h($current).'"><fieldset class="policy-fields"'.$disabled.'>'
        .'<legend>'.h(t('review_select')).'</legend><div class="policy-options">';
    foreach (REVIEW_POLICY_MODES as $mode) {
        echo '<label class="policy-choice"><input type="radio" name="mode" value="'.$mode.'"'
            .($formMode === $mode ? ' checked' : '').'><span>'.h(t('review_mode_'.$mode)).'</span></label>';
    }
    echo '</div><div class="policy-window"><div><div class="policy-window-inner"><label for="protection-seconds">'.h(t('review_window')).'</label>'
        .'<div class="policy-duration"><input id="protection-seconds" name="seconds" inputmode="decimal" maxlength="9" value="'
        .h($formSeconds).'" aria-describedby="protection-help"><span>'.h(t('review_seconds')).'</span></div>'
        .'<div class="policy-help dim" id="protection-help"><p>'.h(t('review_window_hint')).'</p>'
        .'<p>'.h(t('review_window_example')).'</p></div></div></div></div></fieldset>'
        .'<p class="dim small">'.h(t('review_future')).'</p><div class="policy-actions">'
        .'<button type="submit" class="primary"'.$disabled.'>'.site_icon('save').h(t('review_save')).'</button>'
        .'<a href="'.h(url(['p'=>'admin','a'=>'history'])).'">'.h(t('adm_decision_history')).'</a></div></form></section>'.review_after_card($target);
    page_foot();
}
