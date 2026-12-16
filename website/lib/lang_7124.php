<?php
declare(strict_types=1);

// 7.12.4: the texts of the website release 7.12.4 (the pages named at the keys)
function lang_words_7124(): array
{
    $en = [
        // pages/mail.php: the field of the test e-mail
        'mail_adm_test_ph' => 'e.g. you@example.com',
        // pages/antifake.php: the known gaps of the archive accepted (job gaps_ack of the worker) and the way back
        'af_gaps_ack_button' => 'Accept the known gaps',
        'af_gaps_ack_title' => 'Accept the known gaps?',
        'af_gaps_ack_confirm' => 'The history of these accounts from before %s cannot be recovered. After the acceptance this warning goes away; a gap found later brings it back. No data changes.',
        'af_gaps_ack_waiting' => 'the acceptance waits for the background service',
        'af_gaps_ack_done' => 'Known gaps accepted on %s by %s; the data is whole from %s.',
        'af_gaps_unack_button' => 'Withdraw the acceptance',
        'af_gaps_unack_confirm' => 'The warning about the accounts with a cut history comes back.',
        'af_job_kind_gaps_ack' => 'known gaps accepted',
        'af_job_kind_gaps_unack' => 'acceptance of the gaps withdrawn',
        'af_act_gaps_ack' => 'archive: known gaps accepted',
        'af_act_gaps_unack' => 'archive: acceptance of the gaps withdrawn',
        // pages/public.php and lib/climb_history.php: every run of a player on a map, in a dialog of the board
        'pr_col' => 'All runs',
        'pr_button' => 'All runs of %s on this map',
        'pr_title' => 'Runs of %s on %s',
        'pr_none' => 'This player has no runs on this map.',
        'pr_none_filter' => 'No run fits the filters.',
        'pr_sort' => 'Order',
        'pr_sort_run' => 'By number',
        'pr_pb' => 'PB',
        'pr_pb_title' => 'The best run of the player in this mode',
        'pr_all_runs' => 'These runs on the page Runs',
        'pr_count' => 'runs: %s',
        'pr_close' => 'Close',
        'pr_failed' => 'The runs could not be loaded. Try again.',
    ];
    $pl = [
        'mail_adm_test_ph' => 'np. ty@przyklad.pl',
        'af_gaps_ack_button' => 'Akceptuj znane luki',
        'af_gaps_ack_title' => 'Zaakceptować znane luki?',
        'af_gaps_ack_confirm' => 'Historii tych kont sprzed %s nie da się odzyskać. Po akceptacji to ostrzeżenie zniknie; luka znaleziona później przywróci je. Dane się nie zmieniają.',
        'af_gaps_ack_waiting' => 'akceptacja czeka na proces w tle',
        'af_gaps_ack_done' => 'Znane luki zaakceptowane %s przez %s; dane pełne od %s.',
        'af_gaps_unack_button' => 'Cofnij akceptację',
        'af_gaps_unack_confirm' => 'Ostrzeżenie o kontach z przyciętą historią wróci.',
        'af_job_kind_gaps_ack' => 'akceptacja znanych luk',
        'af_job_kind_gaps_unack' => 'cofnięcie akceptacji luk',
        'af_act_gaps_ack' => 'archiwum: znane luki zaakceptowane',
        'af_act_gaps_unack' => 'archiwum: cofnięta akceptacja luk',
        'pr_col' => 'Wszystkie runy',
        'pr_button' => 'Wszystkie runy gracza %s na tej mapie',
        'pr_title' => 'Runy gracza %s na mapie %s',
        'pr_none' => 'Ten gracz nie ma runów na tej mapie.',
        'pr_none_filter' => 'Żaden run nie pasuje do filtrów.',
        'pr_sort' => 'Kolejność',
        'pr_sort_run' => 'Wg numeru',
        'pr_pb' => 'PB',
        'pr_pb_title' => 'Najlepszy run gracza w tym trybie',
        'pr_all_runs' => 'Te runy na stronie Runy',
        'pr_count' => 'runów: %s',
        'pr_close' => 'Zamknij',
        'pr_failed' => 'Nie udało się wczytać runów. Spróbuj ponownie.',
    ];
    return ['en' => $en, 'pl' => $pl];
}
