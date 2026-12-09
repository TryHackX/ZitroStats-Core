<?php
// 7.5.1: the words of the game profiles linked to an account (lib/profile_links.php), the window that confirms an
// operation of the panel (assets/app.js, guardConfirm), the chat beside the live map and the map uploads of every
// server in the list of servers.
declare(strict_types=1);

function lang_words_751(): array
{
    $en = [
        // a game profile linked to the account with its password from the game
        'acc_link_title' => 'Link a game profile',
        'acc_link_help' => 'A profile you play without Steam belongs to an account of the game (of your computer, with its password from the game), apart from this one. Set a password in the game (/register <password>), then link it here with the profile and that password: its profiles join this account with their statistics. Ratings and lists saved while signed in with that password stay with that account (they come back when you unlink it).',
        'acc_link_server' => 'Server', 'acc_link_profile' => 'Profile name or #number', 'acc_link_pass' => 'Password of the profile in the game',
        'acc_link_btn' => 'Link',
        'acc_link_done' => 'Linked: %s and the other profiles of its game account belong to this account now.',
        'acc_link_bad' => 'Wrong name or password, or the profile has no password yet (/register in the game) or plays with Steam.',
        'acc_link_mine' => 'This profile is on this account already.',
        'acc_link_limit' => 'An account links at most %d game accounts.',
        'acc_linked' => 'linked', 'acc_linked_hint' => 'Linked with a password from the game',
        'acc_unlink' => 'Unlink',
        'acc_unlink_q' => 'Unlink %s from this account? Its statistics stay in the game, and its password links it again.',
        'acc_unlink_q_many' => 'Unlink %s from this account? The other profiles of its game account (%d) go with it. Its password links them again.',
        'acc_unlinked' => 'Unlinked: %s.',
        'acc_link_signin' => 'This game profile is linked to an account of the website: sign in with that account (for example with Steam).',
        'acc_none_here_link' => 'Played there without Steam? Those statistics are on the account of your computer: set its password in the game with /register, join once through Steam, then move that account into this one below.',
        // the window that confirms an operation of the panel
        'guard_text' => 'Confirm with your password.', 'guard_text_captcha' => 'Confirm with your password and the verification.',
        'guard_captcha' => 'Complete the verification first.', 'captcha_save' => 'Save the CAPTCHA settings',
        // the chat beside the live map
        'live_chat_hide' => 'Hide the chat', 'live_chat_show' => 'Show the chat',
        'live_chat_width' => 'Width of the chat: drag it, or use the arrow keys',
        // the map uploads of every server, in the list of servers
        'srv_uploads' => 'Map uploads', 'srv_uploads_limits' => 'Limits', 'srv_uploads_none' => 'no map rotation',
        'srv_uploads_saved' => 'Map uploads of %s: %s.', 'srv_uploads_save' => 'Save who may upload maps to %s',
    ];
    $pl = [
        'acc_link_title' => 'Połącz profil z gry',
        'acc_link_help' => 'Profil grany bez Steam należy do konta z gry (Twojego komputera, z hasłem ustawionym w grze), osobnego od tego. Ustaw hasło w grze (/register <hasło>) i połącz je tutaj, podając profil i to hasło: jego profile dołączą do tego konta razem ze statystykami. Oceny i listy zapisane po zalogowaniu tym hasłem zostają przy tamtym koncie (wrócą po odłączeniu).',
        'acc_link_server' => 'Serwer', 'acc_link_profile' => 'Nazwa profilu albo #numer', 'acc_link_pass' => 'Hasło profilu w grze',
        'acc_link_btn' => 'Połącz',
        'acc_link_done' => 'Połączono: %s i pozostałe profile jego konta z gry należą teraz do tego konta.',
        'acc_link_bad' => 'Zła nazwa albo hasło, albo profil nie ma jeszcze hasła (/register w grze) lub gra przez Steam.',
        'acc_link_mine' => 'Ten profil już jest na tym koncie.',
        'acc_link_limit' => 'Do jednego konta można połączyć najwyżej %d kont z gry.',
        'acc_linked' => 'połączony', 'acc_linked_hint' => 'Połączony hasłem z gry',
        'acc_unlink' => 'Odłącz',
        'acc_unlink_q' => 'Odłączyć %s od tego konta? Statystyki zostają w grze, a hasło profilu połączy go ponownie.',
        'acc_unlink_q_many' => 'Odłączyć %s od tego konta? Razem z nim odłączysz pozostałe profile jego konta z gry (%d). Hasło połączy je ponownie.',
        'acc_unlinked' => 'Odłączono: %s.',
        'acc_link_signin' => 'Ten profil z gry jest połączony z kontem strony: zaloguj się tamtym kontem (np. przez Steam).',
        'acc_none_here_link' => 'Konto grane tam bez Steam? Jego statystyki są na koncie komputera: ustaw mu hasło w grze komendą /register, wejdź raz przez Steam, potem przenieś je do tego konta poniżej.',
        'guard_text' => 'Potwierdź swoim hasłem.', 'guard_text_captcha' => 'Potwierdź hasłem i weryfikacją.',
        'guard_captcha' => 'Najpierw ukończ weryfikację.', 'captcha_save' => 'Zapisz ustawienia CAPTCHA',
        'live_chat_hide' => 'Schowaj czat', 'live_chat_show' => 'Pokaż czat',
        'live_chat_width' => 'Szerokość czatu: przeciągnij albo użyj strzałek',
        'srv_uploads' => 'Wysyłanie map', 'srv_uploads_limits' => 'Limity', 'srv_uploads_none' => 'bez rotacji map',
        'srv_uploads_saved' => 'Wysyłanie map na %s: %s.', 'srv_uploads_save' => 'Zapisz, kto wysyła mapy na %s',
    ];
    return ['en' => $en, 'pl' => $pl];
}
