<?php
// php tests/website/lists_saved.php: a list of maps saved as it was (lib/lists.php list_edit) keeps its date, so it does
// not come first among the lists changed last; a change of its title, text or visibility gives it today's.
declare(strict_types=1);
require __DIR__ . '/moderation.inc';
moderation_site('member', ['lists' => true]);
$viewer = community_viewer();
q("INSERT INTO zs_web_lists (id, owner, server_id, title, note, visibility, created, updated) VALUES (5, UNHEX(?), 1, 'Easy maps', 'For a start', 'private', 100, 100)", [$viewer['owner']]);
$state = static fn(): array => [val('SELECT title FROM zs_web_lists'), val('SELECT note FROM zs_web_lists'), val('SELECT visibility FROM zs_web_lists'), val('SELECT updated FROM zs_web_lists') > 100];
$saved = t('ml_saved', 'Easy maps');
same($saved, list_edit($viewer, 5, ' Easy maps ', 'For a start', null)['message'], 'saved without a change');
same($saved, list_edit($viewer, 5, 'Easy maps', 'For a start', false)['message'], 'private as it was');
same(['Easy maps', 'For a start', 'private', false], $state(), 'its date stays');
list_edit($viewer, 5, 'Easy maps', 'For a start', true);
same(['Easy maps', 'For a start', 'public', true], $state(), 'made public: changed now');
q('UPDATE zs_web_lists SET updated=100');
list_edit($viewer, 5, 'Easy maps', 'For the first day', null);
same(['Easy maps', 'For the first day', 'public', true], $state(), 'another text: changed now');
q("UPDATE zs_web_lists SET owner=UNHEX(?)", [community_owner('steam:4')]);
check(refusal(static fn() => list_edit($viewer, 5, 'Easy maps', 'For the first day', null)) !== '', "another member's list is refused also without a change");
echo "Lists saved OK\n";
