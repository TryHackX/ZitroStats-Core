<?php
// php tests/website/requests_menu.php: 7.7.0 (audit WWW-34). "My requests" in the menu and on the account page
// (lib/layout.php, pages/account.php) shows when notifications are on or a kind of request is offered
// (lib/requests.php requests_offered). Asking to take a map out of the rotation (req_unrotate) did not count: with it
// the only kind on and the notifications off, a player could ask but found no way to the request. Each kind alone
// now opens the page; unrotate only when the database takes it (request_kinds).
declare(strict_types=1);
require __DIR__ . '/../../website/lib/requests.php';

$GLOBALS['set'] = [];
$GLOBALS['unrotate_table'] = true;
function community_ready(): bool { return true; }
function has_table(string $t): bool { return true; }
function community_settings(): array { return $GLOBALS['set']; }
function social_ready(string $what): bool { return $what === 'unrotate' && $GLOBALS['unrotate_table']; }
function check(bool $ok, string $what): void
{
    if (!$ok) throw new RuntimeException($what);
    echo "[ OK ] $what\n";
}
$none = ['req_rotation'=>false, 'req_unrotate'=>false, 'req_coop'=>false, 'notify'=>false];
foreach (['req_rotation', 'req_unrotate', 'req_coop'] as $kind) {
    $GLOBALS['set'] = [$kind=>true] + $none;
    check(requests_offered(), "$kind alone (notifications off): the page of the requests is offered");
}
$GLOBALS['set'] = $none;
check(!requests_offered(), 'no kind on: not offered');
$GLOBALS['set'] = ['req_unrotate'=>true] + $none;
$GLOBALS['unrotate_table'] = false;
check(!requests_offered(), 'unrotate on, but the database without it: not offered');
echo "Requests menu OK\n";
