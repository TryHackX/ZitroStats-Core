<?php
declare(strict_types=1);

// 7.15.0: the progress between a player's own runs, the typical time, the heat map on the map preview, the hit zones, the
// returns and visits of the players, the countries of the visits, "My week" of the own data and the preview of the limits
function lang_words_7150(): array
{
    $en = [
        // IDEA-04
        'prog_title' => 'Progress', 'prog_vs' => 'Against the best before: %s (%s)', 'prog_gain' => '%s faster', 'prog_loss' => '%s slower',
        'prog_cp' => 'CP %s', 'prog_finish' => 'Finish', 'prog_part' => '%s–%s%%', 'prog_auto' => 'Parts of the way (no checkpoints).',
        'prog_total' => 'Total', 'prog_none' => 'No parts to compare.', 'prog_col' => 'Progress',
        // IDEA-06
        'typ_best' => 'Best %s', 'typ_typical' => 'typical %s', 'typ_of' => '(median of the last %s)',
        // IDEA-21, IDEA-09, IDEA-10
        'heat_one_scale' => 'one scale for both pictures', 'heat_cell' => 'Square (x, y)', 'heat_kills_col' => 'Kills', 'heat_deaths_col' => 'Deaths',
        'heat_share' => 'Share', 'heat_totals' => 'In all: %s kills, %s deaths.',
        'fls_title' => 'Fights on this map', 'fls_count' => '%s newest fights', 'fls_dist' => 'Distance', 'fls_dist_aria' => '%s fights, %s estimated',
        'fls_measured' => 'measured', 'fls_estimated' => 'estimated', 'fls_dist_unknown' => 'unknown: %s', 'fls_zones' => 'Last hit',
        'fls_zones_aria' => 'head %s, body %s, legs %s', 'fls_zones_note' => 'The zone of the hit that ended the fight.', 'fls_zone_unknown' => 'not told: %s',
        // IDEA-13, IDEA-14, IDEA-16
        'af_ret_title' => 'Returns of new accounts', 'af_ret_lead' => 'New accounts by the week of their first day: how many came back within 1, 7 and 30 days.',
        'af_ret_week' => 'Week', 'af_ret_new' => 'New', 'af_ret_d' => '%s d', 'af_ret_none' => 'No new accounts with a whole history yet.',
        'af_ret_young' => 'Too early to tell', 'af_ret_small' => 'Fewer than %s accounts',
        'af_vl_title' => 'More visits or longer visits', 'af_vl_lead' => 'Visits by week: their length and what changed the time against the week before.',
        'af_vl_median' => 'Median', 'af_vl_quart' => 'Middle half', 'af_vl_by_count' => 'From count', 'af_vl_by_length' => 'From length',
        'af_vl_gap_tip' => 'A break of the archive falls in this week.', 'af_vl_note' => 'A visit may join a few returns: no exact match time.',
        'af_cg_other' => 'Other (%s)', 'af_cg_other_tip' => 'Countries with fewer than %s accounts, together.', 'af_cg_unknown' => 'No place',
        // IDEA-25
        'afw_title' => 'My week', 'afw_last7' => 'last 7 days', 'afw_this_week' => 'this week', 'afw_off' => 'Do not show',
        'afw_day_tip' => '%s: %s visits began, %s', 'afw_src_archive' => 'From the website archive', 'afw_src_game' => 'From the list of the game',
        'afw_range' => 'the list goes back to %s', 'afw_part' => 'the week may be incomplete', 'afw_pref' => 'Show',
        'afw_pref_help' => 'In My data of AntiFake: the visits by the day they began.',
        // IDEA-19
        'sys_lp_title' => 'Limits preview', 'sys_lp_lead' => 'What these limits would delete today. Counted only: nothing is deleted.',
        'sys_lp_server' => 'Server', 'sys_lp_keep' => 'Fights: days', 'sys_lp_mb' => 'Fights: MB', 'sys_lp_afdays' => 'AntiFake visits: days', 'sys_lp_go' => 'Count',
        'sys_lp_fights' => 'Fights: %s would go (%s), the oldest kept from %s.', 'sys_lp_passes' => 'First pass %s, all in %s passes.',
        'sys_lp_now' => 'Now: %s fights, %s counted of %s allowed (70%% of the size).', 'sys_lp_paused' => 'Fights: deleting paused (0 days or 0 MB).',
        'sys_lp_more' => 'Stopped after %s fights: there are more.', 'sys_lp_visits' => 'AntiFake visits: %s would go, the oldest kept from %s.',
        // 7.15.1: the comments with links to other sites
        'set_cmt_link_check' => 'Comments with links to other sites wait for a look of the moderation', 'cmtm_links' => 'With links',
        'cmt_link_wait' => 'Link to check', 'cmt_link_ok' => 'Link is fine', 'cmt_link_seen_now' => 'The links of the comment are marked as checked.',
        'cmt_link_seen_already' => 'This comment has no link waiting for a look.', 'log_cmt_linkok' => 'checked the links of a comment',
    ];
    $pl = [
        'prog_title' => 'Postęp', 'prog_vs' => 'Względem poprzedniego rekordu: %s (%s)', 'prog_gain' => 'szybciej o %s', 'prog_loss' => 'wolniej o %s',
        'prog_cp' => 'CP %s', 'prog_finish' => 'Meta', 'prog_part' => '%s–%s%%', 'prog_auto' => 'Części drogi (bez checkpointów).',
        'prog_total' => 'Razem', 'prog_none' => 'Brak odcinków do porównania.', 'prog_col' => 'Postęp',
        'typ_best' => 'Rekord %s', 'typ_typical' => 'typowo %s', 'typ_of' => '(mediana %s ostatnich)',
        'heat_one_scale' => 'jedna skala dla obu obrazów', 'heat_cell' => 'Pole (x, y)', 'heat_kills_col' => 'Zabójstwa', 'heat_deaths_col' => 'Śmierci',
        'heat_share' => 'Udział', 'heat_totals' => 'Razem: %s zabójstw, %s śmierci.',
        'fls_title' => 'Walki na tej mapie', 'fls_count' => '%s najnowszych walk', 'fls_dist' => 'Odległość', 'fls_dist_aria' => '%s walk, w tym %s szacowanych',
        'fls_measured' => 'zmierzona', 'fls_estimated' => 'szacowana', 'fls_dist_unknown' => 'nieznana: %s', 'fls_zones' => 'Ostatnie trafienie',
        'fls_zones_aria' => 'głowa %s, tułów %s, nogi %s', 'fls_zones_note' => 'Strefa trafienia, które zakończyło walkę.', 'fls_zone_unknown' => 'nieznana: %s',
        'af_ret_title' => 'Powroty nowych kont', 'af_ret_lead' => 'Nowe konta według tygodnia pierwszego dnia: ile wróciło w ciągu 1, 7 i 30 dni.',
        'af_ret_week' => 'Tydzień', 'af_ret_new' => 'Nowe', 'af_ret_d' => '%s d', 'af_ret_none' => 'Brak nowych kont z pełną historią.',
        'af_ret_young' => 'Za wcześnie', 'af_ret_small' => 'Mniej niż %s kont',
        'af_vl_title' => 'Więcej wizyt czy dłuższe', 'af_vl_lead' => 'Wizyty według tygodni: ich długość i co zmieniło czas względem tygodnia wcześniej.',
        'af_vl_median' => 'Mediana', 'af_vl_quart' => 'Środkowa połowa', 'af_vl_by_count' => 'Z liczby', 'af_vl_by_length' => 'Z długości',
        'af_vl_gap_tip' => 'W tym tygodniu jest przerwa archiwum.', 'af_vl_note' => 'Wizyta może łączyć kilka powrotów: to nie dokładny czas meczu.',
        'af_cg_other' => 'Pozostałe (%s)', 'af_cg_other_tip' => 'Kraje z mniej niż %s kontami, razem.', 'af_cg_unknown' => 'Brak miejsca',
        'afw_title' => 'Mój tydzień', 'afw_last7' => 'ostatnie 7 dni', 'afw_this_week' => 'ten tydzień', 'afw_off' => 'Nie pokazuj',
        'afw_day_tip' => '%s: początków wizyt %s, %s', 'afw_src_archive' => 'Z archiwum strony', 'afw_src_game' => 'Z listy gry',
        'afw_range' => 'lista sięga do %s', 'afw_part' => 'tydzień może być niepełny', 'afw_pref' => 'Pokaż',
        'afw_pref_help' => 'W Moich danych AntiFake: wizyty według dnia rozpoczęcia.',
        'sys_lp_title' => 'Podgląd limitów', 'sys_lp_lead' => 'Co te limity usunęłyby dziś. Tylko liczenie: nic nie jest usuwane.',
        'sys_lp_server' => 'Serwer', 'sys_lp_keep' => 'Walki: dni', 'sys_lp_mb' => 'Walki: MB', 'sys_lp_afdays' => 'Wizyty AntiFake: dni', 'sys_lp_go' => 'Policz',
        'sys_lp_fights' => 'Walki: zniknęłoby %s (%s), najstarsza zostaje z %s.', 'sys_lp_passes' => 'Pierwszy przebieg %s, całość w %s przebiegach.',
        'sys_lp_now' => 'Teraz: %s walk, liczone %s z dozwolonych %s (70%% rozmiaru).', 'sys_lp_paused' => 'Walki: usuwanie wstrzymane (0 dni lub 0 MB).',
        'sys_lp_more' => 'Zatrzymano po %s walkach: jest ich więcej.', 'sys_lp_visits' => 'Wizyty AntiFake: zniknęłoby %s, najstarsza zostaje z %s.',
        // 7.15.1: komentarze z linkami do innych stron
        'set_cmt_link_check' => 'Komentarze z linkami do innych stron trafiają do sprawdzenia', 'cmtm_links' => 'Z linkami',
        'cmt_link_wait' => 'Link do sprawdzenia', 'cmt_link_ok' => 'Link w porządku', 'cmt_link_seen_now' => 'Linki komentarza oznaczono jako sprawdzone.',
        'cmt_link_seen_already' => 'Ten komentarz nie ma linku do sprawdzenia.', 'log_cmt_linkok' => 'sprawdzono linki komentarza',
    ];
    return ['en' => $en, 'pl' => $pl];
}
