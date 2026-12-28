<?php
// 7.5.1: the words of the game profiles linked to an account (lib/profile_links.php), the window that confirms an
// operation of the panel (assets/app.js, guardConfirm), the chat beside the live map and the map uploads of every
// server in the list of servers.
declare(strict_types=1);

function lang_words_751(): array
{
    $en = [
        // a game profile linked to the account with its password from the game
        'acc_link_profile' => 'Profile name or #number', 'acc_link_pass' => 'Password of the profile in the game',
        'acc_link_bad' => 'Wrong name or password, or the profile has no password yet (/register <password> <password> in the game) or plays with Steam.',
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
    ];
    $pl = [
        'acc_link_profile' => 'Nazwa profilu albo #numer', 'acc_link_pass' => 'Hasło profilu w grze',
        'acc_link_bad' => 'Zła nazwa albo hasło, albo profil nie ma jeszcze hasła (/register <hasło> <hasło> w grze) lub gra przez Steam.',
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
    ];
    return ['en' => $en, 'pl' => $pl];
}
