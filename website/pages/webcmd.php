<?php
declare(strict_types=1);

// p=webcmd: the commands of the game typed in the chat of the website (lib/webcmd.php), JSON for assets/chat.js.
//   POST text, as: runs one; &job=: its answer once it has come; &list=: the commands for the hints;
//   &line=: the answer of a public command - a page of its own without the script
function page_webcmd(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    $sid = server_id();
    $say = static function (int $code, array $out): void {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $code === 200] + $out, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    };
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        header('Cache-Control: private, no-store');
        [$code, $out] = webcmd_post($sid);
        $say($code, $out);
        return;
    }
    if (get_str('list', 2) !== '') {
        // the address changes with the list, the language and who may see it
        $on = webcmd_ready($sid) && (player_current() !== null || is_admin());
        header('Cache-Control: ' . ($on ? 'private, max-age=86400' : 'private, no-store'));
        $say($on ? 200 : 403, ['commands' => $on ? webcmd_offer($sid) : []]);
        return;
    }
    header('Cache-Control: private, no-store');
    if (get_str('job', 40) !== '') {
        [$code, $out] = webcmd_poll($sid, get_str('job', 40), get_str('as', 8) === 'admin');
        $say($code, $out);
        return;
    }
    if (!client_rate_ok('webcmd-open', 120, 60)) {
        $say(429, ['message' => t('rate_limited')]);
        return;
    }
    $answer = webcmd_shared($sid, get_int('line'));
    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        $say($answer === null ? 404 : 200, $answer === null ? ['message' => t('cmd_gone')] : ['answer' => $answer]);
        return;
    }
    if ($answer === null) {
        page_error(404, t('cmd_gone'));
        return;
    }
    page_head(t('cmd_answer_to', $answer['text']), 'server');
    echo '<section class="card"><h1>' . site_icon('command') . h(t('cmd_answer_to', $answer['text'])) . '</h1><p class="dim">' . h($answer['name']) . ' · ' . h(server_name()) . ' · '
        . live_time($answer['t'], 'H:i:s') . '</p><div class="cmd-console" tabindex="0">' . webcmd_lines_html($answer['lines']) . '</div></section>';
    page_foot();
}
