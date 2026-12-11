<?php
declare(strict_types=1);

// 7.7.0: the fixes of the audit of 2026-12-11 (the website): the state of what the game still has to do, said as it is.
function lang_words_770(): array
{
    $en = [
        // Admin -> Community: the messages switched off, and the game's map of their recipients (lib/member_profiles.php)
        'cm_saved_pm_map' => 'Community settings saved, but the game\'s list of the players to tell of new messages could not be emptied, so the game may still tell players of messages. It is tried again at the next save and every hour.',
        'cm_saved_pm_seed' => 'Community settings saved, but the game\'s list of the players to tell of new messages could not be filled: a player hears of messages in the game after the next visit to the website.',
        'cm_pm_map_left' => 'Private messages are off, but the game still has the list of the players to tell of new messages (emptying it failed), so it may still tell them of messages. Saving the settings tries again, and so does the hourly clean-up.',
        // the website's chat: a line is handed to the game host, which may still drop it (lib/webchat.php)
        'webchat_queued' => 'Handed to the server. The line shows in the chat above once the game says it; a busy or stopped server may drop it.',
        'chat_lines_help_sent' => 'What members sent from the website to the game, kept for %d days; a busy or stopped server may have dropped a line. A muted account still reads the chat.',
        // the move of an account without Steam: the website's data follows the game's merge (lib/profile_links.php)
        'acc_move_sent_wait' => 'Sent: the account %s (#%d) goes into %s (#%d). The server does it while it runs, usually within a minute; what the account had on the website follows once it is done, and nothing changes if the server refuses. The state shows below.',
        // a removal from the rotation after its undo window: the answer of the game host (lib/rotation.php, assets/app.js)
        'rot_wait_host' => 'Waiting for the game host',
        'rot_unconfirmed' => 'Not confirmed by the game host yet',
        'rot_refused' => 'Not removed: %s',
        // the players' difficulty of a map changed between the page and the decision (lib/social.php tier_review_decide)
        'tier_rev_changed' => 'The players\' difficulty of this map has changed since the page was shown (now %s). Nothing was decided: look at it again.',
        // a reset of the statistics of maps the server reported as done (lib/map_reset.php; taken without an end is unknown)
        'map_reset_finished' => 'Reset %s: the server saved a backup first, then reset the statistics of the map.',
        'maps_reset_finished' => 'Reset %s: the server saved a backup first, then reset the statistics of all maps.',
        // 7.7.0: the cards of the game profiles in the account
        'acc_records' => 'Records',
        'acc_no_rated' => 'No rated games yet',
        // Admin -> Server data -> Resets: the card of one player before a search
        'rs_active_30' => 'Active (30 days)',
        'rs_player_recent' => 'Seen last',
        // the moderation: where an admin sets the thresholds of rating sprees
        'mod_free_edit' => 'Change the thresholds',
        // the live map: only the chat
        'live_chat_only' => 'Only the chat (hide the map)',
    ];
    $pl = [
        'acc_records' => 'Rekordy',
        'acc_no_rated' => 'Jeszcze bez gier rankingowych',
        'rs_active_30' => 'Aktywni (30 dni)',
        'rs_player_recent' => 'Ostatnio widziani',
        'mod_free_edit' => 'Zmień progi',
        'live_chat_only' => 'Tylko czat (ukryj mapę)',
        'cm_saved_pm_map' => 'Zapisano ustawienia społeczności, ale nie udało się wyczyścić listy graczy, których gra powiadamia o nowych wiadomościach, więc gra może nadal o nich informować. Kolejna próba nastąpi przy następnym zapisie i co godzinę.',
        'cm_saved_pm_seed' => 'Zapisano ustawienia społeczności, ale nie udało się uzupełnić listy graczy, których gra powiadamia o nowych wiadomościach: gracz usłyszy w grze o wiadomościach po następnej wizycie na stronie.',
        'cm_pm_map_left' => 'Prywatne wiadomości są wyłączone, ale gra nadal ma listę graczy do powiadamiania o nowych wiadomościach (nie udało się jej wyczyścić), więc może nadal o nich informować. Zapisanie ustawień ponawia próbę, podobnie jak cogodzinne porządkowanie.',
        'webchat_queued' => 'Przekazano do serwera. Wiadomość pojawi się na czacie powyżej, gdy gra ją wypisze; zajęty lub zatrzymany serwer może ją pominąć.',
        'chat_lines_help_sent' => 'Co członkowie wysłali ze strony do gry, przechowywane przez %d dni; zajęty lub zatrzymany serwer mógł pominąć wiadomość. Wyciszone konto nadal widzi czat.',
        'acc_move_sent_wait' => 'Wysłano: konto %s (#%d) trafi do %s (#%d). Serwer zrobi to, gdy działa, zwykle w ciągu minuty; to, co konto miało na stronie, przejdzie po zakończeniu, a jeśli serwer odmówi, nic się nie zmieni. Stan widać poniżej.',
        'rot_wait_host' => 'Czeka na serwer gry',
        'rot_unconfirmed' => 'Serwer gry jeszcze tego nie potwierdził',
        'rot_refused' => 'Nie usunięto: %s',
        'tier_rev_changed' => 'Trudność tej mapy według graczy zmieniła się od wyświetlenia strony (teraz %s). Nic nie zostało zatwierdzone: sprawdź ją ponownie.',
        'map_reset_finished' => 'Zresetowano %s: serwer najpierw zapisał kopię zapasową, potem wyzerował statystyki mapy.',
        'maps_reset_finished' => 'Zresetowano %s: serwer najpierw zapisał kopię zapasową, potem wyzerował statystyki wszystkich map.',
    ];
    return ['en' => $en, 'pl' => $pl];
}
