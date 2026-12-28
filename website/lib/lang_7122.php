<?php
declare(strict_types=1);

// 7.12.2: which record the column "Last record" of the climb maps goes by, chosen in Admin -> Settings -> Times
// (pages/settings.php, pages/public.php), the page "My requests" (pages/my-requests.php) and the cards of the lists of
// Multikonta and of the journal (pages/antifake.php)
function lang_words_7122(): array
{
    $en = [
        'maps_last_record_tip_pure' => 'When the map\'s PURE record was set; the SAVE record when the map has no PURE record',
        'maps_last_record_tip_pure_only' => 'When the map\'s PURE record was set (a map without one has no date)',
        'maps_last_record_tip_save_only' => 'When the map\'s SAVE record was set (a map without one has no date)',
        'maps_last_record_tip_save' => 'When the map\'s SAVE record was set; the PURE record when the map has no SAVE record',
        'maps_record_of' => 'The date of the %s record',
        'times_last_record' => 'The column "Last record" of the climb maps',
        'times_last_record_pure' => 'PURE, or SAVE when there is no PURE record',
        'times_last_record_pure_only' => 'PURE only',
        'times_last_record_save_only' => 'SAVE only',
        'times_last_record_save' => 'SAVE, or PURE when there is no SAVE record',
        'times_last_record_newer' => 'the newer of PURE and SAVE',
        'times_last_record_better' => 'the better time of PURE and SAVE',
        'maps_last_record_tip_better' => 'When the map\'s record with the better time (PURE or SAVE) was set; PURE when the times are equal',
        'times_last_record_help' => 'The column shows the date of the chosen record with PURE or SAVE beside it, and the list is ordered by it by default, the newest first; maps without such a record stay last.',
        'times_last_record_more' => 'Only "the better time of PURE and SAVE" compares the times: the lower one wins, PURE when they are equal (both are counted the same way, from the first move to the capture, a SAVE run with its loads). The other options never compare times: "PURE, or SAVE when there is no PURE record" takes the PURE record also when the SAVE one is faster, and the SAVE record only when the map has no PURE record (and the same the other way round).',
        'req_my_all' => 'All',
        'req_my_none_state' => 'No requests in this state.',
        'req_my_when' => 'When',
        'req_my_sent' => 'sent %s',
        'req_my_decided' => 'decided %s',
        'af_pairs_found' => 'Pairs: %s',
        'af_log_found' => 'Entries: %s',
        'af_computers_found' => 'Computers: %s',
        'af_addresses_found' => 'Addresses: %s',
        'af_places_found' => 'Places: %s',
    ];
    $pl = [
        'maps_last_record_tip_pure' => 'Kiedy padł rekord PURE mapy; gdy go brak – rekord SAVE',
        'maps_last_record_tip_pure_only' => 'Kiedy padł rekord PURE mapy (mapa bez niego nie ma daty)',
        'maps_last_record_tip_save_only' => 'Kiedy padł rekord SAVE mapy (mapa bez niego nie ma daty)',
        'maps_last_record_tip_save' => 'Kiedy padł rekord SAVE mapy; gdy go brak – rekord PURE',
        'maps_record_of' => 'Data rekordu %s',
        'times_last_record' => 'Kolumna „Ostatni rekord” na liście map Climb',
        'times_last_record_pure' => 'PURE, a gdy go brak – SAVE',
        'times_last_record_pure_only' => 'tylko PURE',
        'times_last_record_save_only' => 'tylko SAVE',
        'times_last_record_save' => 'SAVE, a gdy go brak – PURE',
        'times_last_record_newer' => 'nowszy z PURE i SAVE',
        'times_last_record_better' => 'lepszy czas z PURE i SAVE',
        'maps_last_record_tip_better' => 'Kiedy padł rekord mapy z lepszym czasem (PURE albo SAVE); przy równych czasach PURE',
        'times_last_record_help' => 'Kolumna pokazuje datę wybranego rekordu z dopiskiem PURE albo SAVE, a lista jest według niej domyślnie ułożona, najnowsze najpierw; mapy bez takiego rekordu są zawsze na końcu.',
        'times_last_record_more' => 'Czasy porównuje tylko „lepszy czas z PURE i SAVE”: wygrywa niższy, przy równych PURE (oba liczone tak samo, od pierwszego ruchu do zdobycia flagi, SAVE razem z wczytaniami). Pozostałe opcje nigdy nie porównują czasów: „PURE, a gdy go brak – SAVE” bierze rekord PURE także wtedy, gdy SAVE jest szybszy, a rekord SAVE tylko wtedy, gdy mapa nie ma rekordu PURE (i tak samo odwrotnie).',
        'req_my_all' => 'Wszystkie',
        'req_my_none_state' => 'Brak próśb w tym stanie.',
        'req_my_when' => 'Kiedy',
        'req_my_sent' => 'wysłano %s',
        'req_my_decided' => 'rozpatrzono %s',
        'af_pairs_found' => 'Pary: %s',
        'af_log_found' => 'Wpisy: %s',
        'af_computers_found' => 'Komputery: %s',
        'af_addresses_found' => 'Adresy: %s',
        'af_places_found' => 'Miejsca: %s',
    ];
    return ['en' => $en, 'pl' => $pl];
}
