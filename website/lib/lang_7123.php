<?php
declare(strict_types=1);

// 7.12.3: the texts of the corrections after the audit of 2026-12-15 (pages/mail.php and the others named at the keys)
function lang_words_7123(): array
{
    $en = [
        // pages/mail.php: the account chosen in the form is no longer one of the member's
        'mail_pref_account_gone' => 'The chosen account no longer has an address of yours: nothing was saved, choose the account again.',
        // pages/privacy.php: the archive of the website is off; the panel shows the full data without a mask
        'af_privacy_archive_none' => 'The website keeps no copy of the visits of its own.',
        'af_privacy_who_open' => 'Only the administration; the panel shows the full data without a mask, and every look at an account is recorded (the looks of one person at one account within 10 minutes as one entry).',
        // pages/privacy.php: what the game servers and the website keep of an account
        'prv_game_h' => 'Statistics of the game servers',
        'prv_game' => 'For every account the game servers keep the names it played under, its results, times and runs with their replays. Everybody sees them on this website; in Account → Privacy you choose which parts your profile shows.',
        'prv_game_id' => 'An account is recognised by Steam or by an identifier of the computer. Only the administration sees these and the last IP address.',
        'prv_site_h' => 'Your account on this website',
        'prv_posts_h' => 'What you add', 'prv_posts' => 'These stay until you delete them: %s.',
        'prv_k_rate' => 'ratings', 'prv_k_fav' => 'favourite maps', 'prv_k_list' => 'lists of maps', 'prv_k_cmt' => 'comments', 'prv_k_fr' => 'friends', 'prv_k_fw' => 'followed players',
        'prv_uploads' => 'A map you send keeps the information that it came from you.',
        'prv_msg_h' => 'Private messages', 'prv_msg' => 'The website shows a conversation only to its two people. A message leaves the database when both have deleted it.',
        'prv_msg_report' => 'The moderation sees only a message somebody reported and the one before it.',
        'prv_chat_public' => 'The last lines of the public chat of a game server (at most 50, with the name and the time) are shown on this website, also after a restart of the game, for at most %d days.',
        'prv_chat_h' => 'Chat', 'prv_chat' => 'What you write from this website to the chat of a game server is kept with your account for %d days, for the moderation.',
        'prv_mod_h' => 'Reports and moderation',
        'prv_report' => 'The moderation keeps a copy of a reported comment or message for %d days after its decision, also when the original is deleted.',
        'prv_log' => 'Decisions of the moderation about an account are kept for %d days: the reason and, after a comment was changed, the beginning of its previous words.',
        'prv_mail_h' => 'E-mail',
        'prv_mail' => 'The e-mail address you give in the game is used for a new password, for news about the safety of your account and for the notifications you choose in Account → Notifications and e-mail. The website shows it only in part; the list of sent e-mails is kept for %d days.',
        'prv_login_h' => 'Signing in', 'prv_login' => 'A failed sign-in leaves the IP address it came from for about %d days: this stops people who guess passwords.',
        'prv_limits' => 'Against floods the website counts for %d days how often an account rated, wrote or invited. The counters hold a fingerprint of the network, not the address.',
        'prv_browser_h' => 'Your browser', 'prv_cookies' => 'The website uses only the cookies it needs: for your sign-in and for the chosen language.',
        'prv_outside_none' => 'It loads nothing from other websites.',
        'prv_captcha' => 'Some forms ask %s whether you are a person: your browser connects to that service then.',
        'prv_af_h' => 'Protection of the game servers (AntiFake)',
        // pages/account_antifake.php: the count of the shared accounts covers only the ones looked at
        'af_own_shared_least' => 'at least %s',
        // pages/fights.php: the log has fights, but none fits the filters
        'fl_none_filter' => 'No fight fits the filters (by default the kills by teammates are left out).',
        'fl_show_all' => 'Show all fights',
        // pages/antifake.php: a yes or no in a table
        'yes' => 'yes',
        'no' => 'no',
        // pages/music.php (assets/music-upload.js): files of the same name and size as one in the list
        'music_js_skipped' => 'Left out, because a file of the same name and size is in the list already (%d):',
        'music_js_add_again' => 'Add them anyway',
        'music_js_replace' => 'Replace the ones in the list',
        // lib/layout.php (assets/app.js): the button that shows every time of the page in seconds
        'sec_view_toggle' => 'Times in seconds',
    ];
    $pl = [
        'mail_pref_account_gone' => 'Wybrane konto nie ma już twojego adresu: niczego nie zapisano, wybierz konto ponownie.',
        'af_privacy_archive_none' => 'Strona nie przechowuje własnej kopii wizyt.',
        'af_privacy_who_open' => 'Tylko administracja; panel pokazuje pełne dane bez maski, a każdy wgląd w konto jest zapisywany (wglądy jednej osoby w jedno konto w ciągu 10 minut jako jeden wpis).',
        // pages/privacy.php: what the game servers and the website keep of an account
        'prv_game_h' => 'Statystyki serwerów gry',
        'prv_game' => 'Dla każdego konta serwery gry zapamiętują nazwy, pod którymi grało, wyniki, czasy i runy z powtórkami. Na tej stronie widzi je każdy; w Konto → Prywatność wybierasz, które części pokazuje Twój profil.',
        'prv_game_id' => 'Konto jest rozpoznawane po Steamie albo po identyfikatorze komputera. Te dane i ostatni adres IP widzi tylko administracja.',
        'prv_site_h' => 'Konto na tej stronie',
        'prv_posts_h' => 'Co dodajesz', 'prv_posts' => 'Dopóki ich nie usuniesz, zostają: %s.',
        'prv_k_rate' => 'oceny', 'prv_k_fav' => 'ulubione mapy', 'prv_k_list' => 'listy map', 'prv_k_cmt' => 'komentarze', 'prv_k_fr' => 'znajomi', 'prv_k_fw' => 'obserwowani gracze',
        'prv_uploads' => 'Przy mapie, którą wysyłasz, zostaje informacja, że jest od Ciebie.',
        'prv_msg_h' => 'Prywatne wiadomości', 'prv_msg' => 'Rozmowę strona pokazuje tylko dwóm osobom, które ją prowadzą. Wiadomość znika z bazy, gdy usuną ją obie.',
        'prv_msg_report' => 'Moderacja widzi tylko wiadomość, którą ktoś zgłosił, i tę tuż przed nią.',
        'prv_chat_public' => 'Ostatnie linie publicznego czatu serwera gry (najwyżej 50, z nazwą gracza i godziną) widać na tej stronie, także po ponownym uruchomieniu gry, najdłużej przez %d dni.',
        'prv_chat_h' => 'Czat', 'prv_chat' => 'To, co piszesz z tej strony na czacie serwera gry, zostaje z nazwą konta przez %d dni dla moderacji.',
        'prv_mod_h' => 'Zgłoszenia i moderacja',
        'prv_report' => 'Moderacja przechowuje kopię zgłoszonego komentarza lub wiadomości przez %d dni od swojej decyzji, także po usunięciu oryginału.',
        'prv_log' => 'Decyzje moderacji o koncie zostają przez %d dni: powód, a po zmianie komentarza także początek jego poprzedniej treści.',
        'prv_mail_h' => 'E-mail',
        'prv_mail' => 'Adres e-mail podany w grze służy do ustawienia nowego hasła, wiadomości o bezpieczeństwie konta i powiadomień wybranych w Konto → Powiadomienia i e-mail. Strona pokazuje go tylko częściowo; lista wysłanych e-maili zostaje przez %d dni.',
        'prv_login_h' => 'Logowanie', 'prv_login' => 'Nieudane logowanie zostawia na około %d dni adres IP, z którego przyszło: to chroni przed zgadywaniem haseł.',
        'prv_limits' => 'Przeciw zalewaniu strona liczy przez %d dni, ile razy konto oceniało, pisało i zapraszało. Liczniki zawierają odcisk sieci zamiast adresu.',
        'prv_browser_h' => 'Twoja przeglądarka', 'prv_cookies' => 'Strona używa tylko niezbędnych plików cookie: do logowania i wybranego języka.',
        'prv_outside_none' => 'Niczego nie wczytuje z innych stron.',
        'prv_captcha' => 'Niektóre formularze pytają usługę %s, czy wypełnia je człowiek: przeglądarka łączy się wtedy z tą usługą.',
        'prv_af_h' => 'Ochrona serwerów gry (AntiFake)',
        'af_own_shared_least' => 'co najmniej %s',
        'fl_none_filter' => 'Żadna walka nie pasuje do filtrów (domyślnie pomijane są zabójstwa przez członków drużyny).',
        'fl_show_all' => 'Pokaż wszystkie walki',
        'yes' => 'tak',
        'no' => 'nie',
        'music_js_skipped' => 'Pominięte, bo plik o tej samej nazwie i rozmiarze jest już na liście (%d):',
        'music_js_add_again' => 'Dodaj mimo to',
        'music_js_replace' => 'Zastąp te z listy',
        'sec_view_toggle' => 'Czasy w sekundach',
    ];
    return ['en' => $en, 'pl' => $pl];
}
