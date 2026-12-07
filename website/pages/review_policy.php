<?php
declare(strict_types=1);

const REVIEW_POLICY_MODES = ['manual','top1','top3','legacy'];

function review_policy_seconds(int $ticks): string
{
    return rtrim(rtrim(number_format(ticks_ms($ticks) / 1000, 3, '.', ''), '0'), '.');
}

function review_policy_summary(string $value): string
{
    [$mode,$ticks] = array_pad(explode(':',$value,2),2,'0');
    if (!in_array($mode, REVIEW_POLICY_MODES, true)) return $value;
    $label = t('review_mode_'.$mode);
    if ($mode === 'top1' || $mode === 'top3') {
        $label .= ' · '.t('review_window_summary',review_policy_seconds((int)$ticks));
    }
    return $label;
}

function review_policy_value(mixed $mode, mixed $seconds): ?string
{
    if (!in_array($mode, REVIEW_POLICY_MODES, true)) return null;
    if ($mode === 'manual' || $mode === 'legacy') return $mode.':0';
    if (!is_string($seconds) || !preg_match('/^\d{1,5}(?:[.,]\d{1,3})?$/D', trim($seconds))) return null;
    $seconds = (float)str_replace(',', '.', trim($seconds));
    return $seconds <= 86400 ? $mode.':'.(int)round($seconds * 60) : null;
}

function review_policy_active(int $sid): ?array
{
    foreach (['climb_review_mode','climb_protection_ticks','climb_review_web'] as $column) {
        if (!has_column('zs_server',$column)) return null;
    }
    $row = row('SELECT climb_review_mode mode,climb_protection_ticks ticks,climb_review_web editable FROM zs_server WHERE server_id=?',[$sid]);
    return $row && in_array($row['mode'],REVIEW_POLICY_MODES,true) ? $row : null;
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
        echo '<p class="card">'.h(t('review_old_server')).'</p>';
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
        .'<a href="'.h(url(['p'=>'admin','a'=>'history'])).'">'.h(t('adm_decision_history')).'</a></div></form></section>';
    page_foot();
}
