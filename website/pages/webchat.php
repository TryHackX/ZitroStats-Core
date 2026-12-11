<?php
declare(strict_types=1);

// p=webchat: a line of the website's chat for the game (lib/webchat.php). JSON for assets/app.js; a form
// sent without the script goes back to the page "Server" with the answer as a note.
function page_webchat(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        page_error(405, t('not_found'));
        return;
    }
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    $sid = server_id();
    $answer = webchat_post($sid);
    [$code, $message] = $answer;
    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        // 7.8.0: wid (the game names the message in the live chat) or id (a message of the website)
        echo json_encode(['ok' => $code === 200, 'message' => $message] + ($answer[2] ?? []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    flash($code === 200 ? 'ok' : 'bad', $message);
    redirect(url(['s' => $sid, 'p' => 'server']));
}
