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
