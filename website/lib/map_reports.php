<?php
// A report of a map: a duplicate of another map, a broken map, content that does not belong on the
// server, someone else's work, wrong details or something else, always with the sender's own words. The
// senders, their blocks and the limits are those of a run's report (lib/run_community.php): who may send is
// the admin's choice under Reports, a robot meets the outside captcha or the site's own code, and the hidden
// field a robot fills in gives it away. The moderators answer under Reports (pages/reports.php).
declare(strict_types=1);

// 'rotation' (the map out of the server's rotation) is a request (lib/requests.php, kind unrotate); only reports sent
// before 7.5.0 have it, and they keep their kind and its words
const MAP_REPORT_KINDS = ['duplicate', 'broken', 'content', 'stolen', 'details', 'rotation', 'other'];

function map_reports_ready(): bool
{
    return has_table('zs_web_map_reports');
}

function map_reports_allowed(): bool
{
    $mode = report_mode();
    return ($mode === 'all' || ($mode === 'members' && player_rating_identity() !== null)) && map_reports_ready();
}

// the name of a map's code in the session (report_image makes the code when its picture is fetched)
function map_report_subject(string $map): string
{
    return server_id() . '@map:' . mb_strtolower($map);
}

function map_report_kind_label(string $kind): string
{
    return in_array($kind, MAP_REPORT_KINDS, true) ? t('map_report_' . $kind) : $kind;
}

// folded under the map, as a run's report under the run: the kind, the words, then at the bottom the limit,
// the verification and the button (a verification stays valid for minutes only: it comes after the words)
function map_report_form(string $map): void
{
    // a name longer than the table of the reports holds
    if (!map_reports_ready() || report_mode() === 'off' || mb_strlen($map) > 64) return;
    if (!map_reports_allowed()) {
        echo '<p class="small"><a href="' . h(player_signin_url()) . '">' . h(t('map_report_signin')) . '</a></p>';
        return;
    }
    $provider = captcha_for('report');
    if (!$provider && !function_exists('imagepng')) return;
    $kept = report_kept(map_report_subject($map));
    echo '<details class="card fold-card report-map" id="report"' . ($kept['reason'] !== '' ? ' open' : '') . '><summary>' . site_icon('flag') . '<strong>' . h(t('map_report')) . '</strong>'
        . '<span>' . h(t('map_report_hint')) . '</span></summary>'
        . '<form method="post" class="report-form" action="' . h(url(['p' => 'map', 'map' => $map])) . '">' . csrf_field()
        . '<input type="hidden" name="map_report" value="1">'
        . '<fieldset class="report-kinds"><legend>' . h(t('map_report_kind')) . '</legend>';
    foreach (MAP_REPORT_KINDS as $kind) {
        if ($kind === 'rotation') continue;
        echo '<label class="report-kind"><input type="radio" name="kind" value="' . $kind . '" required' . ($kept['kind'] === $kind ? ' checked' : '') . '><span><strong>' . h(t('map_report_' . $kind))
            . '</strong><small>' . h(t('map_report_' . $kind . '_hint')) . '</small></span></label>';
    }
    echo '</fieldset><label class="report-reason"><span>' . h(t('map_report_reason')) . '</span><textarea required minlength="10" maxlength="800" rows="4" name="reason"'
        . ' placeholder="' . h(t('map_report_placeholder')) . '">' . h($kept['reason']) . '</textarea></label>'
        // a person does not see this field and leaves it empty
        . '<div class="hp-field" aria-hidden="true"><label>Leave empty <input type="text" name="hp_extra" tabindex="-1" autocomplete="off"></label></div>'
        . '<div class="report-foot"><small class="dim">' . site_icon('clock') . ' ' . h(t('report_limit')) . '</small><div class="report-verify">';
    if ($provider) {
        echo captcha_widget('report', true);
    } else {
        $nonce = bin2hex(random_bytes(12));
        echo '<input type="hidden" name="nonce" value="' . $nonce . '"><label class="package-code">' . h(t('report_code'))
            . '<span><img width="166" height="48" loading="lazy" alt="' . h(t('report_code')) . '" src="'
            . h(url(['p' => 'api', 'f' => 'reportimg', 'nonce' => $nonce, 'map' => $map])) . '">'
            . '<input required minlength="6" maxlength="6" size="7" autocomplete="off" autocapitalize="characters" spellcheck="false" name="code"></span></label>';
    }
    echo '</div><button class="primary" name="report" value="1">' . site_icon('flag') . h(t('report_send')) . '</button></div></form></details>';
}

// The reports of a sender (its account or its network) in the last five minutes, of runs and of maps together.
// one count for both forms (a report of a run counted only the runs before), so the order of
// the kinds changes nothing.
function report_senders_recent(string $actor, string $network): int
{
    $n = 0;
    foreach (['zs_web_map_reports', 'zs_web_run_reports'] as $table) {
        if (!has_table($table)) continue;
        $n += (int) val("SELECT COUNT(*) FROM $table WHERE created>=UTC_TIMESTAMP()-INTERVAL 5 MINUTE AND (actor=UNHEX(?) OR network=UNHEX(?))",
            [$actor, $network]);
    }
    return $n;
}

function submit_map_report(string $map): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['map_report'])) return;
    $reason = report_reason();
    $kind = post_str('kind', 16);
    $length = mb_strlen($reason);
    $ok = map_reports_allowed() && csrf_ok() && in_array($kind, MAP_REPORT_KINDS, true) && $kind !== 'rotation' && mb_strlen($map) <= 64;
    $message = 'report_invalid';
    if ($ok && ($length < 10 || $length > 800)) {
        $ok = false;
        $message = 'report_length';
    }
    $verify = $ok;
    if ($ok && captcha_for('report')) {
        $ok = captcha_valid('report');
    } elseif ($ok) {
        $nonce = post_str('nonce', 24);
        $entry = $_SESSION['report_challenges'][$nonce] ?? [];
        unset($_SESSION['report_challenges'][$nonce]);
        $ok = ($entry['until'] ?? 0) >= time() && ($entry['run'] ?? '') === map_report_subject($map)
            && hash_equals((string) $entry['answer'], strtoupper(post_str('code', 8)));
    }
    if ($verify && !$ok) $message = 'report_code_bad';
    // the hidden field filled in: a robot hears that the report went and nothing is kept
    if ($ok && trim((string) ($_POST['hp_extra'] ?? '')) !== '') {
        $message = 'map_report_saved';
    } elseif ($ok) {
        // the network: an IPv6 /64 counts as one sender
        $network = community_key('report-net', client_network());
        $identity = player_rating_identity();
        $actor = $identity === null ? $network : community_key('report-account', $identity);
        $keys = array_unique([$actor, $network]);
        sort($keys, SORT_STRING);
        db()->beginTransaction();
        try {
            $blocked = false;
            foreach ($keys as $key) {
                q('INSERT INTO zs_web_report_senders(sender) VALUES(UNHEX(?)) ON DUPLICATE KEY UPDATE sender=VALUES(sender)', [$key]);
                $blocked = (bool) val('SELECT banned FROM zs_web_report_senders WHERE sender=UNHEX(?) FOR UPDATE', [$key]) || $blocked;
            }
            // the limit counts the reports of runs and of maps together
            $recent = report_senders_recent($actor, $network);
            $daily = (int) val('SELECT COUNT(*) FROM zs_web_map_reports WHERE created>=UTC_TIMESTAMP()-INTERVAL 1 DAY AND (actor=UNHEX(?) OR network=UNHEX(?))',
                [$actor, $network]);
            if ($blocked) $message = 'report_blocked';
            elseif ($recent >= 3) $message = 'report_limit';
            elseif ($daily >= 10) $message = 'map_report_daily';
            elseif (val("SELECT 1 FROM zs_web_map_reports WHERE server_id=? AND map_name=? AND actor=UNHEX(?) AND status='open' LIMIT 1", [server_id(), $map, $actor])) {
                $message = 'map_report_again';
            } else {
                q('INSERT INTO zs_web_map_reports(server_id,map_name,kind,actor,network,reason,created) VALUES(?,?,?,UNHEX(?),UNHEX(?),?,UTC_TIMESTAMP())',
                    [server_id(), $map, $kind, $actor, $network, $reason]);
                $message = 'map_report_saved';
            }
            db()->commit();
        } catch (Throwable $e) {
            db()->rollBack();
            throw $e;
        }
    }
    flash($message === 'map_report_saved' ? 'ok' : 'warn', t($message, 10, 800));
    $sent = in_array($message, ['map_report_saved', 'map_report_again'], true);
    if (!$sent && $reason !== '' && trim((string) ($_POST['hp_extra'] ?? '')) === '') report_keep(map_report_subject($map), $reason, $kind);
    redirect(url(['p' => 'map', 'map' => $map]) . ($sent ? '' : '#report'));
}

