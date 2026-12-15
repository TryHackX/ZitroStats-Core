<?php
declare(strict_types=1);

// 7.12.1: map packages of servers with shared map files (pages/map-packages.php), the date of the last record of the
// climb maps (pages/public.php), one notification deleted (pages/notifications.php; the decided requests off the list
// went in 7.12.2, the page "My requests" keeps them as history), the
// time and the pages of "My AntiFake data" (pages/account_antifake.php), the days and the last plays of a pair and the
// journal in words (pages/antifake.php)
function lang_words_7121(): array
{
    $en = [
        'up_to_label' => 'Send to',
        'up_shared_note' => 'The map files of %1$s are shared: the package goes to %2$s for review, and once approved its maps reach the other servers too.',
        'up_shared_mate' => 'shared map files',
        'up_shared_tick' => 'The servers with shared map files are ticked: they get the chosen maps as links to the files of this server.',
        'up_lead_policy' => 'The map files of this server are shared: packages sent on its pages go to %1$s, under the upload policy of %1$s.',
        'up_lead_queue' => 'The map files of this server are shared: new packages from its pages wait in the map submissions of %1$s.',
        'up_lead_open' => 'Open %s',
        'srv_uploads_lead' => 'packages go to %s (shared files)',
        'maps_last_record' => 'Last record',
        'maps_last_record_tip' => 'When the newer of the map\'s records (PURE, SAVE) was set',
        'nt_delete_one' => 'Delete this notification',
        'nt_deleted' => 'Notification deleted.',
        'nt_gone' => 'This notification is gone already.',
        'af_own_made' => 'Prepared %1$s (%2$s); kept until %3$s.',
        'af_own_refresh' => 'Ask again',
        'af_own_left' => 'Requests left this hour: %1$s of %2$s.',
        'af_own_next' => 'The requests of this hour are used up: the next one is possible at %s.',
        'af_own_range' => '%1$s–%2$s of %3$s',
        'af_own_names_n' => 'Names (%s)',
        'af_col_days_abc' => 'Days (both · A · B)',
        'af_col_days_tip' => 'Days with play in the window: both accounts on the same day · only account A · only account B',
        'af_days_since' => 'counted since %s',
        'af_days_since_tip' => 'The window of the pair: the last 12 months, or from the first day the data of both accounts is whole (the game had cut the older visits of an account). It is not the start of the archive.',
        'af_col_last_ab_tip' => 'The day each account last played; the time and how long ago in the tooltip of the date',
        'af_logd_on' => 'on',
        'af_logd_off' => 'off',
        'af_logd_visitors' => 'List of the last visitors',
        'af_logd_unknown' => 'The list without the servers\' settings (confirmed)',
        'af_logd_mask' => 'Masking by default',
        'af_logd_resend' => 'The switches sent to the worker again',
        'af_logd_ask' => 'Request no. %s of a player for his own data (My AntiFake data): this account was in the answer',
    ];
    $pl = [
        'up_to_label' => 'Wyślij na serwer',
        'up_shared_note' => 'Serwery %1$s mają wspólne pliki map: paczka trafi do sprawdzenia na serwer %2$s, a po zatwierdzeniu jej mapy dostaną też pozostałe.',
        'up_shared_mate' => 'wspólne pliki map',
        'up_shared_tick' => 'Serwery ze wspólnymi plikami map są zaznaczone: dostaną wybrane mapy jako linki do plików tego serwera.',
        'up_lead_policy' => 'Pliki map tego serwera są wspólne: paczki wysłane z jego stron trafiają na serwer %1$s i obowiązują zasady wysyłania serwera %1$s.',
        'up_lead_queue' => 'Pliki map tego serwera są wspólne: nowe paczki z jego stron czekają w nadesłanych mapach serwera %1$s.',
        'up_lead_open' => 'Otwórz: %s',
        'srv_uploads_lead' => 'paczki trafiają na %s (wspólne pliki)',
        'maps_last_record' => 'Ostatni rekord',
        'maps_last_record_tip' => 'Kiedy padł nowszy z rekordów mapy (PURE, SAVE)',
        'nt_delete_one' => 'Usuń to powiadomienie',
        'nt_deleted' => 'Usunięto powiadomienie.',
        'nt_gone' => 'Tego powiadomienia już nie ma.',
        'af_own_made' => 'Przygotowane %1$s (%2$s); ważne do %3$s.',
        'af_own_refresh' => 'Pobierz ponownie',
        'af_own_left' => 'Pozostałe prośby w tej godzinie: %1$s z %2$s.',
        'af_own_next' => 'Prośby na tę godzinę są wykorzystane: następna będzie możliwa o %s.',
        'af_own_range' => '%1$s–%2$s z %3$s',
        'af_own_names_n' => 'Nazwy (%s)',
        'af_col_days_abc' => 'Dni (razem · A · B)',
        'af_col_days_tip' => 'Dni z grą w oknie: oba konta tego samego dnia · tylko konto A · tylko konto B',
        'af_days_since' => 'liczone od %s',
        'af_days_since_tip' => 'Okno pary: ostatnie 12 miesięcy albo od pierwszego dnia, od którego dane obu kont są pełne (starsze wizyty konta gra już skróciła). To nie jest początek archiwum.',
        'af_col_last_ab_tip' => 'Dzień ostatniej gry konta A i konta B; godzina i „ile temu” w podpowiedzi daty',
        'af_logd_on' => 'wł.',
        'af_logd_off' => 'wył.',
        'af_logd_visitors' => 'Lista ostatnio odwiedzających',
        'af_logd_unknown' => 'Lista bez ustawień serwerów (potwierdzone)',
        'af_logd_mask' => 'Maskowanie domyślnie',
        'af_logd_resend' => 'Przełączniki wysłane ponownie do usługi w tle',
        'af_logd_ask' => 'Prośba nr %s gracza o jego własne dane („Moje dane AntiFake”): to konto było w odpowiedzi',
    ];
    return ['en' => $en, 'pl' => $pl];
}
